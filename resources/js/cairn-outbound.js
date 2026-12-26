/*
 * Reports links followed to other sites.
 *
 * An optional part of the beacon, sent only when the OutboundLinks recorder is
 * switched on. It says which host a click led to and which page it was made
 * on. The rest of the address stays in the browser: a URL can carry a token or
 * name a person, and the host is the part that answers the question.
 *
 * It never delays or cancels the click. sendBeacon() hands the message to the
 * browser, which delivers it after the page has gone.
 */
(function (window, document) {
    'use strict';

    var script = document.currentScript;
    var endpoint = script && script.getAttribute('data-cairn-endpoint');
    var navigator = window.navigator;

    if (!endpoint || !navigator.sendBeacon) { return; }

    if (navigator.doNotTrack === '1' || navigator.globalPrivacyControl === true) { return; }

    function clicked(event) {
        // The middle button opens a link and arrives as auxclick. The right
        // one arrives there too, and only opens a menu.
        if (event.button > 1) { return; }

        var link = event.target && event.target.closest && event.target.closest('a[href]');

        if (!link || !/^https?:$/.test(link.protocol) || link.hostname === location.hostname) { return; }

        // Read on every click rather than once, so opting out takes effect
        // on the page it happened on.
        if (document.cookie.indexOf('cairn_opt_out=') !== -1) { return; }

        try {
            navigator.sendBeacon(endpoint, new Blob([JSON.stringify({
                url: location.pathname,
                outbound: link.hostname
            })], { type: 'application/json' }));
        } catch (e) {}
    }

    // Captured, so a handler on the page that stops the event does not hide it.
    document.addEventListener('click', clicked, true);
    document.addEventListener('auxclick', clicked, true);
})(window, document);
