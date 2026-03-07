<?php
/**
 * Signed Posts — Uninstall handler.
 *
 * Runs when the plugin is deleted via the WordPress admin. Removes plugin data
 * according to the cleanup preferences configured by the site administrator in
 * their user profile. All data is preserved by default (opt-in deletion).
 *
 * @package SignedPosts
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$wppgps_delete_post_sigs = '1' === get_option( 'wppgps_delete_post_signatures', '0' );
$wppgps_delete_user_urls = '1' === get_option( 'wppgps_delete_user_key_urls', '0' );
$wppgps_delete_user_dids = '1' === get_option( 'wppgps_delete_user_did_identifiers', '0' );

// Remove all post signatures and method meta if requested.
if ( $wppgps_delete_post_sigs && function_exists( 'delete_post_meta_by_key' ) ) {
	delete_post_meta_by_key( '_wppgps_signature' );
	delete_post_meta_by_key( '_wppgps_sig_method' );
}

// Remove all stored OpenPGP public key URLs from user meta if requested.
if ( $wppgps_delete_user_urls ) {
	delete_metadata( 'user', 0, 'pgp_key_url', '', true );
}

// Remove all stored DID identifiers from user meta if requested.
if ( $wppgps_delete_user_dids ) {
	delete_metadata( 'user', 0, 'did_identifier', '', true );
}

// Always remove plugin options themselves.
delete_option( 'wppgps_delete_post_signatures' );
delete_option( 'wppgps_delete_user_key_urls' );
delete_option( 'wppgps_delete_user_did_identifiers' );
