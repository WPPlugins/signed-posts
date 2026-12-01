(function () {
  'use strict';

  // --- Badge helpers (same as signed-posts.did.js; each script is self-contained) ---
  function ensureBadgeNotInsideLinks() {
    var badges = document.querySelectorAll('.wppgps-author-badge');
    if (!badges || !badges.length) return;
    badges.forEach(function (badge) {
      try {
        var anchor = badge.closest('a');
        if (anchor && anchor.contains(badge) && anchor.parentNode) {
          if (anchor.nextSibling) {
            anchor.parentNode.insertBefore(badge, anchor.nextSibling);
          } else {
            anchor.parentNode.appendChild(badge);
          }
        }
      } catch (e) {}
    });
  }
  function replaceBadgeTokens(postId, token) {
    if (!token) return;
    var i18n = (typeof wppgpsData !== 'undefined' && wppgpsData.i18n) ? wppgpsData.i18n : {};
    var initialBadgeText = i18n.signedKeyId || 'Signed - KeyID: ';
    var walker = document.createTreeWalker(
      document.body,
      NodeFilter.SHOW_TEXT,
      {
        acceptNode: function (node) {
          if (!node.nodeValue || node.nodeValue.indexOf(token) === -1) {
            return NodeFilter.FILTER_SKIP;
          }
          return NodeFilter.FILTER_ACCEPT;
        }
      }
    );
    var nodes = [], n;
    while ((n = walker.nextNode())) nodes.push(n);
    for (var i = 0; i < nodes.length; i++) {
      var node = nodes[i], value = node.nodeValue, idx;
      while ((idx = value.indexOf(token)) !== -1) {
        var before = value.slice(0, idx), after = value.slice(idx + token.length);
        node.nodeValue = before;
        var tmp = document.createElement('span');
        tmp.innerHTML = '' +
          '<span class="wppgps-author-badge" data-post-id="' + String(postId) + '">' +
          '<span class="dashicons dashicons-shield wppgps-author-shield wppgps-author-shield--pending" aria-hidden="true"></span>' +
          '<span class="wppgps-author-fp" aria-live="polite" aria-atomic="true" hidden>' +
          '<span class="wppgps-author-fp-text">' + initialBadgeText + '</span>' +
          '<span class="wppgps-author-fp-value">••••••</span>' +
          '</span>' +
          '</span>';
        var badgeEl = tmp.firstChild;
        if (node.parentNode) {
          node.parentNode.insertBefore(badgeEl, node.nextSibling);
          var afterNode = document.createTextNode(after);
          node.parentNode.insertBefore(afterNode, badgeEl.nextSibling);
          node = afterNode;
          value = after;
        } else {
          break;
        }
      }
    }
  }
  function setBadgeState(state, keyText) {
    var postId = (typeof wppgpsData !== 'undefined' && wppgpsData.postId) ? wppgpsData.postId : 0;
    var i18n = (typeof wppgpsData !== 'undefined' && wppgpsData.i18n) ? wppgpsData.i18n : {};
    var badge = document.querySelector('.wppgps-author-badge[data-post-id="' + postId + '"]');
    if (!badge) return;
    var shield = badge.querySelector('.wppgps-author-shield');
    var fpWrap = badge.querySelector('.wppgps-author-fp');
    var fpText = badge.querySelector('.wppgps-author-fp-text');
    var fpVal  = badge.querySelector('.wppgps-author-fp-value');
    if (!shield) return;
    shield.classList.remove('wppgps-author-shield--pending','wppgps-author-shield--valid','wppgps-author-shield--invalid','wppgps-author-shield--error');
    if (state === 'valid') {
      shield.classList.add('wppgps-author-shield--valid');
      if (fpText) fpText.textContent = i18n.signedKeyId || 'Signed - KeyID: ';
      if (fpVal && keyText) fpVal.textContent = keyText;
      if (fpWrap) fpWrap.hidden = false;
    } else if (state === 'invalid') {
      shield.classList.add('wppgps-author-shield--invalid');
      if (fpText) fpText.textContent = i18n.invalidSigKeyId || 'Invalid signature - KeyID: ';
      if (fpVal && keyText) fpVal.textContent = keyText;
      if (fpWrap) fpWrap.hidden = false;
    } else if (state === 'error') {
      shield.classList.add('wppgps-author-shield--error');
      if (fpText) fpText.textContent = i18n.verificationError || 'Verification error: ';
      if (fpVal && keyText) fpVal.textContent = keyText;
      if (fpWrap) fpWrap.hidden = false;
    } else {
      shield.classList.add('wppgps-author-shield--pending');
    }
  }

  // --- UI helpers for the bottom status card ---
  function setStatus(cssClass, text) {
    var resultDiv = document.getElementById('pgp-verification-result');
    if (!resultDiv) return;
    resultDiv.className = 'pgp-status-container ' + cssClass;
    var span = resultDiv.querySelector('.pgp-status-text') || resultDiv.firstChild;
    if (span) span.textContent = text;
  }
  function setSourceText(txt) {
    var el = document.getElementById('pgp-key-url-link');
    if (el) el.textContent = txt;
  }
  function setResultDetails(txt) {
    var el = document.getElementById('pgp-result-details');
    if (el) el.textContent = txt;
  }

  // --- OpenPGP verification (detached, ASCII-armored signature) ---

  // Downloads the author's public key(s) from the URL set in their profile.
  async function fetchPublicKeys(url) {
    var res = await fetch(url, { mode: 'cors', credentials: 'omit' });
    if (!res.ok) throw new Error('Failed to fetch public key (' + res.status + ')');
    var armoredKeys = await res.text();
    return openpgp.readKeys({ armoredKeys: armoredKeys });
  }

  // Verifies the detached signature of the canonical post content.
  // Resolves to { ok, keyId, reason } and rejects only on unexpected errors.
  async function verifyDetachedSignature(signatureArmored, messageText, publicKeys) {
    var signature = await openpgp.readSignature({ armoredSignature: signatureArmored });
    var message = await openpgp.createMessage({ text: messageText });
    var result = await openpgp.verify({
      message: message,
      signature: signature,
      verificationKeys: publicKeys
    });
    var sig = result.signatures[0];
    if (!sig) throw new Error('No signature found');
    var keyId = sig.keyID.toHex().toUpperCase();
    try {
      await sig.verified; // rejects when the signature is not valid
      return { ok: true, keyId: keyId, reason: '' };
    } catch (e) {
      return { ok: false, keyId: keyId, reason: (e && e.message) ? e.message : '' };
    }
  }

  // --- Main init ---
  function init() {
    var cfg = (typeof wppgpsData !== 'undefined') ? wppgpsData : {};
    var i18n = cfg.i18n || {};
    var postId = cfg.postId || 0;
    var token  = cfg.badgeToken || ('[[WPPGPS_BADGE:' + postId + ']]');
    replaceBadgeTokens(postId, token);
    ensureBadgeNotInsideLinks();

    if (!cfg.signature || !cfg.publicKeyUrl) {
      // Nothing to verify, but we still placed the badge out of links
      return;
    }

    // The method label is already rendered (and translated) by PHP.
    setSourceText(cfg.publicKeyUrl);
    setStatus('pgp-status-pending', i18n.fetchingKey || '🔍 Fetching public key...');
    setBadgeState('pending');

    (async function () {
      try {
        if (typeof openpgp === 'undefined') {
          throw new Error('OpenPGP.js is not loaded');
        }
        var publicKeys = await fetchPublicKeys(cfg.publicKeyUrl);

        setStatus('pgp-status-pending', i18n.verifyingSignature || '🔏 Verifying signature...');
        var res = await verifyDetachedSignature(cfg.signature, cfg.message || '', publicKeys);

        if (res.ok) {
          setStatus('pgp-status-correct', i18n.verificationCorrect || '✅ SIGNATURE VALID');
          setResultDetails((i18n.validSignature || 'Valid signature. KeyID: ') + res.keyId);
          setBadgeState('valid', res.keyId);
        } else {
          setStatus('pgp-status-incorrect', i18n.verificationIncorrect || '❌ SIGNATURE INVALID');
          setResultDetails((i18n.invalidSignature || 'Invalid signature. KeyID: ') + res.keyId + (res.reason ? ' (' + res.reason + ')' : ''));
          setBadgeState('invalid', res.keyId);
        }
        ensureBadgeNotInsideLinks();
      } catch (err) {
        var msg = (err && err.message) ? err.message : String(err);
        setStatus('pgp-status-error', i18n.errorVerifying || '⚠️ ERROR verifying signature');
        setResultDetails((i18n.verificationError || 'Verification error: ') + msg);
        setBadgeState('error', msg);
        ensureBadgeNotInsideLinks();
      }
    })();
  }

  if (document.readyState === 'complete' || document.readyState === 'interactive') {
    init();
  } else {
    document.addEventListener('DOMContentLoaded', init);
  }
})();
