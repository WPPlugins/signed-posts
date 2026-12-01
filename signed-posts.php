<?php
/**
 * Plugin Name: Signed Posts
 * Plugin URI:  https://wordpress.org/plugins/signed-posts/
 * Description: Attach an OpenPGP or DID signature to a post. The visitor's browser checks it against the author's published key.
 * Version:     0.6
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Tested up to PHP: 8.5
 * Author:      Marc Armengou
 * Author URI:  https://www.marcarmengou.com/
 * Text Domain: signed-posts
 * License:     GPLv2 or later
 *
 * @package SignedPosts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// -----------------------------------------------------------
// Utilities
// -----------------------------------------------------------

/**
 * Returns the canonical post content string used for signing and verification.
 *
 * Normalises line endings to LF, trims surrounding whitespace, and appends a
 * trailing newline so the string matches what the author signed.
 *
 * @param int $post_id The ID of the post whose content should be normalised.
 * @return string Normalised post content ready for signature verification.
 */
function wppgps_normalize_post_content_for_signing( int $post_id ): string {
	$signed_message = get_post_field( 'post_content', $post_id, 'raw' );
	$signed_message = str_replace( "\r\n", "\n", $signed_message );
	$signed_message = trim( $signed_message );
	if ( ! empty( $signed_message ) ) {
		$signed_message .= "\n";
	}
	return $signed_message;
}

/**
 * Returns cached signature data for a given post.
 *
 * Fetches and caches (in a static variable) the signature, method, author
 * identity meta, and derived flags for the post. This avoids repeated
 * get_post_meta / get_user_meta calls across wppgps_enqueue_scripts,
 * wppgps_append_signature_block, and wppgps_should_append_badge within the
 * same request.
 *
 * @param int $post_id The post ID to retrieve signature data for.
 * @return array{
 *     signature: string,
 *     method: string,
 *     author_id: int,
 *     pgp_key_url: string,
 *     did_identifier: string,
 *     has_identity: bool
 * } Associative array of signature-related data for the post.
 */
function wppgps_get_post_signature_data( int $post_id ): array {
	static $cache = array();

	if ( isset( $cache[ $post_id ] ) ) {
		return $cache[ $post_id ];
	}

	$signature = get_post_meta( $post_id, '_wppgps_signature', true );
	$method    = get_post_meta( $post_id, '_wppgps_sig_method', true );
	if ( ! in_array( $method, array( 'openpgp', 'did:key', 'did:web' ), true ) ) {
		$method = 'openpgp';
	}

	$author_id      = (int) get_post_field( 'post_author', $post_id );
	$pgp_key_url    = (string) get_user_meta( $author_id, 'pgp_key_url', true );
	$did_identifier = (string) get_user_meta( $author_id, 'did_identifier', true );
	$has_identity   = ( 'openpgp' === $method ) ? ( '' !== $pgp_key_url ) : ( '' !== $did_identifier );

	$cache[ $post_id ] = array(
		'signature'      => (string) $signature,
		'method'         => $method,
		'author_id'      => $author_id,
		'pgp_key_url'    => $pgp_key_url,
		'did_identifier' => $did_identifier,
		'has_identity'   => $has_identity,
	);

	return $cache[ $post_id ];
}

// -----------------------------------------------------------
// Activation
// -----------------------------------------------------------

/**
 * Registers default plugin options when the plugin is activated.
 *
 * Sets all cleanup-on-uninstall preferences to '0' (preserve data) if they
 * have not been set before. Uses add_option so existing values are never
 * overwritten on re-activation.
 *
 * @return void
 */
function wppgps_activate(): void {
	if ( false === get_option( 'wppgps_delete_post_signatures', false ) ) {
		add_option( 'wppgps_delete_post_signatures', '0', '', false );
	}
	if ( false === get_option( 'wppgps_delete_user_key_urls', false ) ) {
		add_option( 'wppgps_delete_user_key_urls', '0', '', false );
	}
	if ( false === get_option( 'wppgps_delete_user_did_identifiers', false ) ) {
		add_option( 'wppgps_delete_user_did_identifiers', '0', '', false );
	}
}
register_activation_hook( __FILE__, 'wppgps_activate' );

// -----------------------------------------------------------
// 1. BACKEND: Author profile fields (OpenPGP URL + DID)
// -----------------------------------------------------------

/**
 * Renders the OpenPGP public key URL field in the user profile screen.
 *
 * Only the profile owner can edit the field; other users see it as read-only.
 *
 * @param WP_User $user The user object whose profile is being displayed.
 * @return void
 */
function wppgps_add_user_profile_fields( WP_User $user ): void {
	$pgp_key_url   = (string) get_user_meta( $user->ID, 'pgp_key_url', true );
	$readonly_attr = ( get_current_user_id() === (int) $user->ID ) ? '' : 'readonly';
	?>
	<h2><?php esc_html_e( 'Signed Posts Settings', 'signed-posts' ); ?></h2>
	<h3><?php esc_html_e( 'OpenPGP', 'signed-posts' ); ?></h3>
	<table class="form-table" role="presentation">
		<tr>
			<th><label for="pgp_key_url"><?php esc_html_e( 'URL of your OpenPGP Public Key', 'signed-posts' ); ?></label></th>
			<td>
				<input type="url" name="pgp_key_url" id="pgp_key_url" value="<?php echo esc_attr( $pgp_key_url ); ?>" class="regular-text" <?php echo esc_attr( $readonly_attr ); ?> />
				<p class="description">
					<?php esc_html_e( 'Full URL to your OpenPGP public key. Must be hosted externally with CORS enabled. This URL is the trusted source for verification.', 'signed-posts' ); ?>
				</p>
			</td>
		</tr>
	</table>
	<?php
}
add_action( 'show_user_profile', 'wppgps_add_user_profile_fields' );
add_action( 'edit_user_profile', 'wppgps_add_user_profile_fields' );

/**
 * Renders the Decentralized Identifier (DID) field in the user profile screen.
 *
 * Only the profile owner can edit the field; other users see it as read-only.
 *
 * @param WP_User $user The user object whose profile is being displayed.
 * @return void
 */
function wppgps_add_user_profile_fields_did( WP_User $user ): void {
	$did           = (string) get_user_meta( $user->ID, 'did_identifier', true );
	$readonly_attr = ( get_current_user_id() === (int) $user->ID ) ? '' : 'readonly';
	?>
	<h3><?php esc_html_e( 'Decentralized Identifiers (DID)', 'signed-posts' ); ?></h3>
	<table class="form-table" role="presentation">
		<tr>
			<th><label for="did_identifier"><?php esc_html_e( 'Your DID (did:key or did:web)', 'signed-posts' ); ?></label></th>
			<td>
				<input type="text" name="did_identifier" id="did_identifier" value="<?php echo esc_attr( $did ); ?>" class="regular-text" <?php echo esc_attr( $readonly_attr ); ?> placeholder="did:key:z6Mk... or did:web:example.com" />
				<p class="description">
					<?php esc_html_e( 'Used for verifying detached JWS (Ed25519). For did:web, ensure a valid https://<host>/.well-known/did.json exists.', 'signed-posts' ); ?>
				</p>
			</td>
		</tr>
	</table>
	<?php
}
add_action( 'show_user_profile', 'wppgps_add_user_profile_fields_did', 11 );
add_action( 'edit_user_profile', 'wppgps_add_user_profile_fields_did', 11 );

/**
 * Saves the OpenPGP key URL and DID identifier from the user profile form.
 *
 * Both values can only be changed by the profile owner, so nobody else can
 * swap the key that verifies someone else's posts.
 *
 * @param int $user_id The ID of the user whose profile is being saved.
 * @return void
 */
function wppgps_save_user_profile_fields( int $user_id ): void {
	if ( ! current_user_can( 'edit_user', $user_id ) ) {
		return;
	}
	if ( ! isset( $_POST['_wpnonce'] ) ) {
		return;
	}
	$nonce = sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) );
	if ( ! wp_verify_nonce( $nonce, 'update-user_' . $user_id ) ) {
		return;
	}

	// OpenPGP URL: only the profile owner may change it. An empty value clears it.
	if ( get_current_user_id() === $user_id && isset( $_POST['pgp_key_url'] ) ) {
		$raw_url = trim( sanitize_text_field( wp_unslash( $_POST['pgp_key_url'] ) ) );
		if ( '' === $raw_url ) {
			delete_user_meta( $user_id, 'pgp_key_url' );
		} else {
			// Only http(s) URLs are kept; esc_url_raw() returns '' for anything else.
			$url = esc_url_raw( $raw_url, array( 'http', 'https' ) );
			if ( '' !== $url ) {
				update_user_meta( $user_id, 'pgp_key_url', $url );
			}
		}
	}

	// DID: only the profile owner may change it.
	if ( get_current_user_id() === $user_id && isset( $_POST['did_identifier'] ) ) {
		$val = sanitize_text_field( wp_unslash( $_POST['did_identifier'] ) );
		if ( '' === $val || preg_match( '#^did:(key|web):#', $val ) ) {
			update_user_meta( $user_id, 'did_identifier', $val );
		}
	}
}
add_action( 'personal_options_update', 'wppgps_save_user_profile_fields' );
add_action( 'edit_user_profile_update', 'wppgps_save_user_profile_fields' );

// -----------------------------------------------------------
// 1.1 ADMIN: Uninstall cleanup preferences UI
// -----------------------------------------------------------

/**
 * Renders the uninstall cleanup preference checkboxes in the user profile screen.
 *
 * Only visible to administrators (manage_options capability). The checkboxes
 * control which plugin data is deleted when the plugin is uninstalled.
 *
 * @return void
 */
function wppgps_render_cleanup_checkboxes(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$del_sigs = get_option( 'wppgps_delete_post_signatures', '0' ) === '1';
	$del_urls = get_option( 'wppgps_delete_user_key_urls', '0' ) === '1';
	$del_dids = get_option( 'wppgps_delete_user_did_identifiers', '0' ) === '1';
	?>
	<h2><?php esc_html_e( 'Cleanup preferences for Signed Posts', 'signed-posts' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'On plugin uninstall', 'signed-posts' ); ?></th>
			<td>
				<fieldset>
					<?php wp_nonce_field( 'wppgps_cleanup_save', 'wppgps_cleanup_nonce' ); ?>
					<p>
						<label for="wppgps_delete_user_key_urls">
						<input type="checkbox" name="wppgps_delete_user_key_urls" id="wppgps_delete_user_key_urls" value="1" <?php checked( $del_urls ); ?> />
						<?php esc_html_e( 'Delete all public key URLs stored in user meta', 'signed-posts' ); ?>
						</label>
					</p>
					<p>
						<label for="wppgps_delete_user_did_identifiers" style="margin-left: 12px;">
						<input type="checkbox" name="wppgps_delete_user_did_identifiers" id="wppgps_delete_user_did_identifiers" value="1" <?php checked( $del_dids ); ?> />
						<?php esc_html_e( 'Delete all DID identifiers stored in user meta', 'signed-posts' ); ?>
						</label>
					</p>
					<p>
						<label for="wppgps_delete_post_signatures" style="margin-left: 12px;">
						<input type="checkbox" name="wppgps_delete_post_signatures" id="wppgps_delete_post_signatures" value="1" <?php checked( $del_sigs ); ?> />
						<?php esc_html_e( 'Delete all signatures stored in post meta. You will need to re-sign and paste the signature on all posts if you check this box.', 'signed-posts' ); ?>
						</label>
					</p><br />
				</fieldset>
			</td>
		</tr>
	</table>
	<?php
}
add_action( 'show_user_profile', 'wppgps_render_cleanup_checkboxes', 20 );
add_action( 'edit_user_profile', 'wppgps_render_cleanup_checkboxes', 20 );

/**
 * Saves the uninstall cleanup preferences submitted from the user profile form.
 *
 * Requires the manage_options capability and a valid nonce. Each preference
 * defaults to '0' (preserve data) when its checkbox is not present in the
 * POST data.
 *
 * @return void
 */
function wppgps_save_cleanup_checkboxes(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$nonce = isset( $_POST['wppgps_cleanup_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['wppgps_cleanup_nonce'] ) ) : '';
	if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wppgps_cleanup_save' ) ) {
		return;
	}
	update_option( 'wppgps_delete_post_signatures', isset( $_POST['wppgps_delete_post_signatures'] ) ? '1' : '0', false );
	update_option( 'wppgps_delete_user_key_urls', isset( $_POST['wppgps_delete_user_key_urls'] ) ? '1' : '0', false );
	update_option( 'wppgps_delete_user_did_identifiers', isset( $_POST['wppgps_delete_user_did_identifiers'] ) ? '1' : '0', false );
}
add_action( 'personal_options_update', 'wppgps_save_cleanup_checkboxes' );
add_action( 'edit_user_profile_update', 'wppgps_save_cleanup_checkboxes' );

// -----------------------------------------------------------
// 2. BACKEND: Metabox (signature + method selector)
// -----------------------------------------------------------

/**
 * Registers the Signed Posts metabox on the post edit screen.
 *
 * @return void
 */
function wppgps_add_metabox(): void {
	add_meta_box(
		'wppgps_signature_box',
		esc_html__( 'Signed Posts', 'signed-posts' ),
		'wppgps_metabox_callback',
		'post',
		'normal',
		'high'
	);
}
add_action( 'add_meta_boxes', 'wppgps_add_metabox' );

/**
 * Renders the content of the Signed Posts metabox.
 *
 * Displays the signature method selector, the current verification source,
 * and the signature textarea. Only the post author can edit the signature
 * field; other users see it as read-only.
 *
 * @param WP_Post $post The post object being edited.
 * @return void
 */
function wppgps_metabox_callback( WP_Post $post ): void {
	wp_nonce_field( 'wppgps_save_data', 'wppgps_nonce' );

	$sig    = (string) get_post_meta( $post->ID, '_wppgps_signature', true );
	$method = (string) get_post_meta( $post->ID, '_wppgps_sig_method', true );
	if ( ! in_array( $method, array( 'openpgp', 'did:key', 'did:web' ), true ) ) {
		$method = 'openpgp';
	}

	$post_author_id  = (int) $post->post_author;
	$current_user_id = get_current_user_id();
	$is_author       = ( $post_author_id === $current_user_id );
	$pgp_key_url     = (string) get_user_meta( $post_author_id, 'pgp_key_url', true );
	$did_id          = (string) get_user_meta( $post_author_id, 'did_identifier', true );
	$source          = ( 'openpgp' === $method ) ? $pgp_key_url : $did_id;
	?>
	<p>
		<label for="wppgps_sig_method"><strong><?php esc_html_e( 'Signature method', 'signed-posts' ); ?></strong></label><br/>
		<select id="wppgps_sig_method" name="wppgps_sig_method">
			<option value="openpgp" <?php selected( $method, 'openpgp' ); ?>>OpenPGP</option>
			<option value="did:key" <?php selected( $method, 'did:key' ); ?>>DID (did:key)</option>
			<option value="did:web" <?php selected( $method, 'did:web' ); ?>>DID (did:web)</option>
		</select>
	</p>
	<?php
	if ( 'openpgp' === $method && empty( $pgp_key_url ) ) {
		echo '<p style="color: #b32d2e; font-weight: bold;">⚠️ ' . esc_html__( 'ERROR: The post author has NOT configured their OpenPGP Public Key URL.', 'signed-posts' ) . '</p>';
		echo '<p>' . esc_html__( 'Please edit your', 'signed-posts' ) . ' <a href="' . esc_url( admin_url( 'profile.php' ) ) . '">' . esc_html__( 'User Profile', 'signed-posts' ) . '</a> ' . esc_html__( 'to add your key URL before signing.', 'signed-posts' ) . '</p>';
	}
	if ( ( 'did:key' === $method || 'did:web' === $method ) && empty( $did_id ) ) {
		echo '<p style="color: #8a5a00; font-weight: bold;">⚠️ ' . esc_html__( 'WARNING: The post author has NOT configured a DID in their profile.', 'signed-posts' ) . '</p>';
	}
	$readonly = $is_author ? '' : 'readonly';
	?>
	<p>
		<strong><?php esc_html_e( 'Verification source:', 'signed-posts' ); ?></strong>
		<code><?php echo esc_html( '' !== $source ? $source : '—' ); ?></code>
	</p>
	<label for="wppgps_signature"><?php esc_html_e( 'Content signature (OpenPGP ASCII armor OR JWS compact detached, depending on method):', 'signed-posts' ); ?></label>
	<textarea id="wppgps_signature" name="wppgps_signature" rows="8" style="width:100%;" placeholder="<?php echo ( 'openpgp' === $method ) ? esc_attr__( '-----BEGIN PGP SIGNATURE-----...', 'signed-posts' ) : esc_attr__( 'eyJhbGciOiJFZERTQSIsImI2NCI6ZmFsc2UsImtpZCI6ImRpZDp...<detached JWS>', 'signed-posts' ); ?>" <?php echo esc_attr( $readonly ); ?>><?php echo esc_textarea( $sig ); ?></textarea>
	<p style="font-size: 0.9em; color: #555;">
		*<?php esc_html_e( 'Only the original author can save or modify the signature. This prevents manipulation by Editors or Administrators.', 'signed-posts' ); ?>*
	</p>
	<?php
}

/**
 * Saves the signature method and signature value from the post edit screen.
 *
 * Only the original post author can save or modify signature data. Runs on
 * save_post but skips autosaves.
 *
 * @param int $post_id The ID of the post being saved.
 * @return int The post ID, unchanged.
 */
function wppgps_save_post_data( int $post_id ): int {
	if ( ! isset( $_POST['wppgps_nonce'] ) ) {
		return $post_id;
	}
	$nonce = sanitize_text_field( wp_unslash( $_POST['wppgps_nonce'] ) );
	if ( ! wp_verify_nonce( $nonce, 'wppgps_save_data' ) ) {
		return $post_id;
	}
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return $post_id;
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return $post_id;
	}
	$post_author_id = (int) get_post_field( 'post_author', $post_id );
	if ( get_current_user_id() !== $post_author_id ) {
		return $post_id;
	}
	if ( isset( $_POST['wppgps_sig_method'] ) ) {
		$method = sanitize_text_field( wp_unslash( $_POST['wppgps_sig_method'] ) );
		if ( in_array( $method, array( 'openpgp', 'did:key', 'did:web' ), true ) ) {
			update_post_meta( $post_id, '_wppgps_sig_method', $method );
		}
	}
	if ( isset( $_POST['wppgps_signature'] ) ) {
		update_post_meta(
			$post_id,
			'_wppgps_signature',
			sanitize_textarea_field( wp_unslash( $_POST['wppgps_signature'] ) )
		);
	}
	return $post_id;
}
add_action( 'save_post', 'wppgps_save_post_data' );

// -----------------------------------------------------------
// 3. FRONTEND: Enqueue, Signature block & Author badge
// -----------------------------------------------------------

/**
 * Exposes verification data to a front-end script as the global wppgpsData.
 *
 * An inline script is used instead of wp_localize_script() because the latter
 * runs html_entity_decode() on every string value. Post content that contains
 * HTML entities (for example &amp;) would then reach the browser different
 * from what the author signed, and the verification would wrongly fail.
 *
 * @param string               $handle Handle of the script that consumes the data.
 * @param array<string, mixed> $data   Data to expose.
 * @return void
 */
function wppgps_add_script_data( string $handle, array $data ): void {
	$json = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP );
	if ( false === $json ) {
		return;
	}
	wp_add_inline_script( $handle, 'window.wppgpsData = ' . $json . ';', 'before' );
}

/**
 * Returns the translated strings used by the front-end verification scripts.
 *
 * @return array<string, string> Strings keyed by the names the scripts expect.
 */
function wppgps_get_js_strings(): array {
	return array(
		'signedKeyId'           => __( 'Signed - KeyID: ', 'signed-posts' ),
		'invalidSigKeyId'       => __( 'Invalid signature - KeyID: ', 'signed-posts' ),
		'verificationError'     => __( 'Verification error: ', 'signed-posts' ),
		'fetchingKey'           => __( '🔍 Fetching public key...', 'signed-posts' ),
		'resolvingDid'          => __( '🔍 Resolving DID...', 'signed-posts' ),
		'verifyingSignature'    => __( '🔏 Verifying signature...', 'signed-posts' ),
		'verificationCorrect'   => __( '✅ SIGNATURE VALID', 'signed-posts' ),
		'verificationIncorrect' => __( '❌ SIGNATURE INVALID', 'signed-posts' ),
		'validSignature'        => __( 'Valid signature. KeyID: ', 'signed-posts' ),
		'invalidSignature'      => __( 'Invalid signature. KeyID: ', 'signed-posts' ),
		'errorVerifying'        => __( '⚠️ ERROR verifying signature', 'signed-posts' ),
		'methodLabel'           => __( 'Verified in your browser with DID (Ed25519 JWS)', 'signed-posts' ),
	);
}

/**
 * Enqueues front-end styles and scripts for signature verification.
 *
 * Only runs on singular post views. Loads the appropriate verification script
 * (OpenPGP.js or DID/WebCrypto) based on the post's signature method, and
 * passes the required data to JavaScript through wppgps_add_script_data().
 *
 * @return void
 */
function wppgps_enqueue_scripts(): void {
	if ( ! is_singular( 'post' ) ) {
		return;
	}
	global $post;
	$data = wppgps_get_post_signature_data( (int) $post->ID );

	if ( empty( $data['signature'] ) || ! $data['has_identity'] ) {
		return;
	}

	wp_enqueue_style( 'wppgps-styles', plugin_dir_url( __FILE__ ) . 'signed-posts.css', array(), '0.6', 'all' );
	if ( ! wp_style_is( 'dashicons', 'enqueued' ) ) {
		wp_enqueue_style( 'dashicons' );
	}

	$message = wppgps_normalize_post_content_for_signing( (int) $post->ID );

	if ( 'openpgp' === $data['method'] ) {
		wp_enqueue_script( 'openpgp-js', plugin_dir_url( __FILE__ ) . 'openpgp.min.js', array(), '6.3.3', true );
		wp_enqueue_script( 'wppgps-verifier', plugin_dir_url( __FILE__ ) . 'signed-posts.js', array( 'openpgp-js' ), '0.6', true );
		wppgps_add_script_data(
			'wppgps-verifier',
			array(
				'postId'       => (int) $post->ID,
				'method'       => 'openpgp',
				'message'      => $message,
				'signature'    => $data['signature'],
				'publicKeyUrl' => $data['pgp_key_url'],
				'badgeToken'   => wppgps_get_author_badge_token( (int) $post->ID ),
				'i18n'         => wppgps_get_js_strings(),
			)
		);
	} else {
		wp_enqueue_script( 'wppgps-did', plugin_dir_url( __FILE__ ) . 'signed-posts.did.js', array(), '0.6', true );
		wppgps_add_script_data(
			'wppgps-did',
			array(
				'postId'     => (int) $post->ID,
				'method'     => $data['method'],
				'message'    => $message,
				'signature'  => $data['signature'],
				'did'        => $data['did_identifier'],
				'badgeToken' => wppgps_get_author_badge_token( (int) $post->ID ),
				'i18n'       => wppgps_get_js_strings(),
			)
		);
	}
}
add_action( 'wp_enqueue_scripts', 'wppgps_enqueue_scripts' );

/**
 * Appends the signature verification status block to the post content.
 *
 * Only runs on singular post views, within the main loop. The block is
 * populated client-side by the verification script.
 *
 * @param string $content The original post content.
 * @return string The post content with the signature block appended, or the
 *                original content if the post is not signed.
 */
function wppgps_append_signature_block( string $content ): string {
	if ( ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}
	global $post;
	$data = wppgps_get_post_signature_data( (int) $post->ID );

	if ( empty( $data['signature'] ) || ! $data['has_identity'] ) {
		return $content;
	}

	$signature_block = '
		<div id="pgp-signature-block" class="pgp-signature-block">
			<div class="pgp-header">
				<h3 class="pgp-title">' . esc_html__( 'Status of the Signature', 'signed-posts' ) . '</h3>
				<span class="pgp-icon" aria-hidden="true">🔒</span>
			</div>
			<div class="pgp-content">
				<div id="pgp-verification-result" class="pgp-status-container" role="status">
					<span class="pgp-status-text pgp-status-pending">' . esc_html__( 'Starting verification...', 'signed-posts' ) . '</span>
				</div>
				<div class="pgp-details">
					<p>
						<span class="pgp-detail-label">' . esc_html__( 'Method:', 'signed-posts' ) . '</span>
						<span id="pgp-method-value" class="pgp-detail-value">' . ( 'openpgp' === $data['method'] ? esc_html__( 'Verified in your browser with OpenPGP.js', 'signed-posts' ) : esc_html__( 'Verified in your browser with DID (Ed25519 JWS)', 'signed-posts' ) ) . '</span>
					</p>
					<p>
						<span class="pgp-detail-label">' . esc_html__( 'Source:', 'signed-posts' ) . '</span>
						<span id="pgp-key-url-link" class="pgp-detail-value pgp-link" style="word-break: break-all;"></span>
					</p>
					<p class="pgp-result-message">
						<span class="pgp-detail-label">' . esc_html__( 'Result:', 'signed-posts' ) . '</span>
						<span id="pgp-result-details" class="pgp-detail-value"></span>
					</p>
						<p class="pgp-note">' . esc_html__( 'The browser compares the post text stored on this site with the signature and the public key published by the author.', 'signed-posts' ) . '</p>
				</div>
			</div>
		</div>
	';

	return $content . $signature_block;
}
add_filter( 'the_content', 'wppgps_append_signature_block' );

// -----------------------------------------------------------
// 3.1 AUTHOR BADGE
// -----------------------------------------------------------

/**
 * Determines whether the author badge should be appended to author output.
 *
 * Returns true only on singular post views, for the post being displayed (not
 * for other posts listed on the page, such as related or latest posts), when
 * the post has a signature and the author has the required identity
 * configured (OpenPGP URL or DID).
 *
 * @return bool True if the badge should be appended; false otherwise.
 */
function wppgps_should_append_badge(): bool {
	if ( ! is_singular( 'post' ) ) {
		return false;
	}
	global $post;
	if ( ! $post || get_queried_object_id() !== (int) $post->ID ) {
		return false;
	}
	$data = wppgps_get_post_signature_data( (int) $post->ID );
	return ( ! empty( $data['signature'] ) && $data['has_identity'] );
}

/**
 * Returns the placeholder token string used to locate the badge insertion point.
 *
 * @param int $post_id The post ID the badge belongs to.
 * @return string The badge placeholder token.
 */
function wppgps_get_author_badge_token( int $post_id ): string {
	return '[[WPPGPS_BADGE:' . $post_id . ']]';
}

/**
 * Appends the author badge placeholder token to author display output.
 *
 * The token is later replaced with the actual badge HTML by the front-end
 * verification script. Skips appending if a token is already present in the
 * output to avoid duplication.
 *
 * @param string $output The current author display string (name or link).
 * @return string The output with the badge token appended, or unchanged.
 */
function wppgps_append_badge_to_output( string $output ): string {
	if ( ! wppgps_should_append_badge() ) {
		return $output;
	}
	if ( false !== strpos( $output, '[[WPPGPS_BADGE:' ) ) {
		return $output;
	}
	global $post;
	return $output . wppgps_get_author_badge_token( (int) $post->ID );
}

/**
 * Removes the badge token from the title attribute of the author posts link.
 *
 * WordPress builds that attribute from get_the_author(), so the token would
 * otherwise show up in the tooltip. The token in the link text is left in place
 * and is replaced by the front-end script.
 *
 * @param string $link The author posts link HTML.
 * @return string The link HTML without the token in its title attribute.
 */
function wppgps_strip_badge_token_from_title( string $link ): string {
	$processor = new WP_HTML_Tag_Processor( $link );
	while ( $processor->next_tag( 'a' ) ) {
		$title = $processor->get_attribute( 'title' );
		if ( is_string( $title ) && 1 === preg_match( '/\[\[WPPGPS_BADGE:\d+\]\]/', $title ) ) {
			$processor->set_attribute( 'title', preg_replace( '/\[\[WPPGPS_BADGE:\d+\]\]/', '', $title ) );
		}
	}
	return $processor->get_updated_html();
}

add_filter( 'the_author_posts_link', 'wppgps_append_badge_to_output', 20 );
add_filter( 'the_author_posts_link', 'wppgps_strip_badge_token_from_title', 30 );
add_filter( 'the_author', 'wppgps_append_badge_to_output', 20 );
add_filter( 'get_the_author', 'wppgps_append_badge_to_output', 20 );
add_filter( 'get_the_author_display_name', 'wppgps_append_badge_to_output', 20 );
