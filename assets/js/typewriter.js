/*!
 * WP Cheshire Typewriter
 * Optional typewriter effect for Cheshire Cat Chatbot replies received over HTTP.
 * License: GPL-3.0-or-later
 *
 * The chatbot's chat.js keeps its functions private, so this script hooks the
 * shared jQuery instead: an ajaxPrefilter wraps the success callback of the
 * "cheshire_plugin_ajax" request. After the chatbot has appended (and
 * sanitized) the reply, the text nodes of the new .bot-message are emptied and
 * refilled progressively. Only Text.nodeValue is ever written: no HTML is
 * built or parsed here. If anything is missing or fails, the reply is shown
 * in full, exactly as without this script.
 */
(function (window, document) {
    'use strict';

    if (window.wpctwLoaded) {
        return;
    }
    window.wpctwLoaded = true;

    /* ------------------------------------------------------------------
     * Configuration (validated server-side, checked again here)
     * ------------------------------------------------------------------ */

    var config = window.wpctwConfig || {};

    function toNumber(value, fallback, min, max) {
        var number = Number(value);
        if (!isFinite(number)) {
            return fallback;
        }
        return Math.min(max, Math.max(min, number));
    }

    var WORDS_PER_SECOND = toNumber(config.wordsPerSecond, 20, 1, 1000);
    var MAX_DURATION_MS = toNumber(config.maxSeconds, 8, 1, 30) * 1000;
    var DEBUG = config.debug === true;

    /* Chatbot details this script depends on (see README, "Safe degradation"). */
    var ACTION = 'cheshire_plugin_ajax';
    var CONTAINER_ID = 'cheshire-chat-messages';
    var BOT_MESSAGE_CLASS = 'bot-message';
    var SKIP_SELECTOR = '.cheshire-related-links';
    var INPUT_SELECTOR = '#cheshire-chat-input';
    /* Controls that must show the full reply first, with the reason logged. */
    var FINISH_ON_CLICK = [
        { selector: '#cheshire-chat-send', reason: 'send button' },
        { selector: '.predefined-response-tag', reason: 'suggested question' },
        { selector: '#cheshire-chat-close', reason: 'chat closed' },
        { selector: '#cheshire-chat-new', reason: 'chat reset' }
    ];

    /* Follow the reply only if the reader is this close to the bottom (px). */
    var NEAR_BOTTOM_PX = 40;

    /* ------------------------------------------------------------------
     * Debug logging (only with the "Debug" setting). Never log reply
     * content: only settings, events, counts and timings.
     * ------------------------------------------------------------------ */

    var PREFIX = '[wp-cheshire-typewriter] ';

    function debugLog(level, message, details) {
        if (!DEBUG || !window.console) {
            return;
        }
        var write = window.console[level] || window.console.log;
        if (details) {
            write.call(window.console, PREFIX + message, details);
        } else {
            write.call(window.console, PREFIX + message);
        }
    }

    function info(message, details) {
        debugLog('info', message, details);
    }

    function warn(message, details) {
        debugLog('warn', message, details);
    }

    function now() {
        return window.performance && window.performance.now ? window.performance.now() : Date.now();
    }

    /* ------------------------------------------------------------------
     * Text segmentation
     * ------------------------------------------------------------------ */

    var segmenter = null;
    try {
        if (typeof Intl !== 'undefined' && typeof Intl.Segmenter === 'function') {
            segmenter = new Intl.Segmenter(undefined, { granularity: 'word' });
        }
    } catch (e) {
        segmenter = null;
    }

    /**
     * Split text into reveal units: one word plus the punctuation and spaces
     * that follow it. Leading non-word characters join the first unit; text
     * without words (for example a lone emoji) is a single unit.
     * Invariant: units.join('') === text.
     *
     * @param {string} text
     * @return {string[]}
     */
    function splitUnits(text) {
        var pieces = [];
        var units = [];
        var pending = '';
        var i;

        if (segmenter) {
            var segments = Array.from(segmenter.segment(text));
            for (i = 0; i < segments.length; i++) {
                pieces.push({ text: segments[i].segment, word: segments[i].isWordLike === true });
            }
        } else {
            var lead = /^\s*/.exec(text)[0];
            var words = text.slice(lead.length).match(/\S+\s*/g) || [];
            if (lead) {
                pieces.push({ text: lead, word: false });
            }
            for (i = 0; i < words.length; i++) {
                pieces.push({ text: words[i], word: true });
            }
        }

        for (i = 0; i < pieces.length; i++) {
            if (pieces[i].word) {
                units.push(pending + pieces[i].text);
                pending = '';
            } else if (units.length) {
                units[units.length - 1] += pieces[i].text;
            } else {
                pending += pieces[i].text;
            }
        }
        if (pending) {
            units.push(pending);
        }
        return units;
    }

    /* ------------------------------------------------------------------
     * Animator
     * ------------------------------------------------------------------ */

    /** The only running animation, or null. */
    var current = null;

    function finishCurrent(reason) {
        if (current) {
            current.finish(reason);
        }
    }

    /** Collect the text nodes to animate, skipping excluded blocks entirely. */
    function collectTextNodes(root) {
        var nodes = [];
        var walker = document.createTreeWalker(
            root,
            NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT,
            {
                acceptNode: function (node) {
                    if (node.nodeType === 1) {
                        // Reject the whole subtree of excluded blocks; walk into other elements.
                        return node.matches(SKIP_SELECTOR) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_SKIP;
                    }
                    // Whitespace-only nodes are invisible: leave them alone.
                    return /\S/.test(node.nodeValue) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP;
                }
            }
        );
        var node = walker.nextNode();
        while (node) {
            nodes.push(node);
            node = walker.nextNode();
        }
        return nodes;
    }

    /**
     * Start revealing the text of `message` progressively.
     *
     * @param {Element} message       The bot message element, already in the page.
     * @param {Element|null} scroller The scrolling container, or null.
     * @param {Function} [onDone]     Called once when the animation ends.
     * @return {{finish: Function}|null} Null when there is nothing to animate.
     */
    function animate(message, scroller, onDone) {
        var textNodes = collectTextNodes(message);
        var items = [];
        var total = 0;
        var i;

        for (i = 0; i < textNodes.length; i++) {
            var text = textNodes[i].nodeValue;
            var units = splitUnits(text);
            items.push({ node: textNodes[i], text: text, units: units });
            total += units.length;
        }
        if (total === 0) {
            info('reply shown at once', { reason: 'no text to animate' });
            return null;
        }

        var duration = Math.min(total / WORDS_PER_SECOND * 1000, MAX_DURATION_MS);
        var hidden = [];
        var itemIndex = 0;   // first item not yet complete
        var unitIndex = 0;   // units shown in that item
        var revealed = 0;    // units shown overall
        var startTime = null;
        var startedAt = now();
        var frame = 0;
        var ended = false;

        var animation = {
            /**
             * Show the full reply at once and stop. Safe to call repeatedly.
             * @param {string} [reason] Why it ended, for the debug log.
             */
            finish: function (reason) {
                if (ended) {
                    return;
                }
                ended = true;
                if (frame) {
                    window.cancelAnimationFrame(frame);
                    frame = 0;
                }
                if (current === animation) {
                    current = null;
                }
                info('typing finished', {
                    reason: reason || 'completed',
                    elapsedMs: Math.round(now() - startedAt),
                    wordsShownBeforeEnd: revealed,
                    words: total
                });
                // Each step is guarded so that one failure cannot hide the rest.
                for (var k = itemIndex; k < items.length; k++) {
                    try {
                        items[k].node.nodeValue = items[k].text;
                    } catch (e) { /* node gone */ }
                }
                restoreHidden();
                items = [];
                if (typeof onDone === 'function') {
                    try {
                        onDone();
                    } catch (e) { /* caller's problem */ }
                }
            }
        };

        /* Excluded blocks stay hidden until the text is complete. */
        function hideExcluded() {
            var blocks = message.querySelectorAll(SKIP_SELECTOR);
            for (var k = 0; k < blocks.length; k++) {
                hidden.push({
                    element: blocks[k],
                    hadStyle: blocks[k].hasAttribute('style'),
                    display: blocks[k].style.display
                });
                blocks[k].style.display = 'none';
            }
        }

        /* Put back the exact original attributes, so the final markup is unchanged. */
        function restoreHidden() {
            for (var k = 0; k < hidden.length; k++) {
                try {
                    hidden[k].element.style.display = hidden[k].display;
                    if (!hidden[k].hadStyle && !hidden[k].element.getAttribute('style')) {
                        hidden[k].element.removeAttribute('style');
                    }
                } catch (e) { /* element gone */ }
            }
            hidden = [];
        }

        /* Show units up to `target` (overall count), touching only changed nodes. */
        function revealTo(target) {
            while (revealed < target && itemIndex < items.length) {
                var item = items[itemIndex];
                var take = Math.min(item.units.length - unitIndex, target - revealed);
                unitIndex += take;
                revealed += take;
                if (unitIndex >= item.units.length) {
                    item.node.nodeValue = item.text;
                    itemIndex++;
                    unitIndex = 0;
                } else {
                    item.node.nodeValue = item.units.slice(0, unitIndex).join('');
                }
            }
        }

        function isNearBottom() {
            return scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight <= NEAR_BOTTOM_PX;
        }

        function step(timestamp) {
            frame = 0;
            try {
                if (ended) {
                    return;
                }
                if (!message.isConnected) {
                    // The chat was reset or redrawn: nothing left to show.
                    animation.finish('message removed');
                    return;
                }
                if (startTime === null) {
                    startTime = timestamp;
                }
                var target = Math.min(total, Math.ceil(total * (timestamp - startTime) / duration));
                if (target > revealed) {
                    // Read layout once, before writing.
                    var follow = scroller ? isNearBottom() : false;
                    revealTo(target);
                    if (follow) {
                        scroller.scrollTop = scroller.scrollHeight;
                    }
                }
                if (revealed >= total) {
                    animation.finish('completed');
                    return;
                }
                frame = window.requestAnimationFrame(step);
            } catch (e) {
                warn('animation error, showing the full reply');
                animation.finish('error');
            }
        }

        // Register first, so any failure below can still be finished.
        finishCurrent('next reply');
        current = animation;
        try {
            hideExcluded();
            for (i = 0; i < items.length; i++) {
                items[i].node.nodeValue = '';
            }
            info('typing started', {
                words: total,
                textNodes: items.length,
                hiddenLinkBlocks: hidden.length,
                plannedMs: Math.round(duration),
                cappedByMaxDuration: duration >= MAX_DURATION_MS
            });
            // No delay: the first word is visible in the same paint as the bubble.
            revealTo(1);
            frame = window.requestAnimationFrame(step);
        } catch (e) {
            warn('cannot start the animation, showing the full reply');
            animation.finish('error');
            return null;
        }
        return animation;
    }

    /* ------------------------------------------------------------------
     * When not to animate
     * ------------------------------------------------------------------ */

    function prefersReducedMotion() {
        try {
            return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
        } catch (e) {
            return false;
        }
    }

    /** @return {string|null} Why the reply must be shown at once, or null. */
    function reasonNotToAnimate() {
        if (typeof window.requestAnimationFrame !== 'function' || typeof document.createTreeWalker !== 'function') {
            return 'browser not supported';
        }
        if (document.visibilityState === 'hidden') {
            return 'tab hidden';
        }
        if (prefersReducedMotion()) {
            return 'reduced motion preferred';
        }
        return null;
    }

    /* ------------------------------------------------------------------
     * Lifecycle: the widget emits no events, so listen to its controls in
     * the capture phase, before its own jQuery handlers run.
     * ------------------------------------------------------------------ */

    document.addEventListener('click', function (event) {
        if (!current || !event.target || !event.target.closest) {
            return;
        }
        for (var i = 0; i < FINISH_ON_CLICK.length; i++) {
            if (event.target.closest(FINISH_ON_CLICK[i].selector)) {
                current.finish(FINISH_ON_CLICK[i].reason);
                return;
            }
        }
    }, true);

    document.addEventListener('keydown', function (event) {
        if (current && event.key === 'Enter' && !event.isComposing
            && event.target && event.target.closest && event.target.closest(INPUT_SELECTOR)) {
            current.finish('enter key');
        }
    }, true);

    document.addEventListener('visibilitychange', function () {
        if (current && document.visibilityState === 'hidden') {
            current.finish('tab hidden');
        }
    });

    /* ------------------------------------------------------------------
     * Hook into the chatbot's HTTP request
     * ------------------------------------------------------------------ */

    function countBotMessages(container) {
        return container.getElementsByClassName(BOT_MESSAGE_CLASS).length;
    }

    /** Called right after the chatbot has handled a successful reply. */
    function handleReply(container, countBefore) {
        var messages = container.getElementsByClassName(BOT_MESSAGE_CLASS);
        if (messages.length !== countBefore + 1) {
            warn('expected one new .' + BOT_MESSAGE_CLASS + ', found ' + (messages.length - countBefore));
            return;
        }
        var reason = reasonNotToAnimate();
        if (reason) {
            info('reply shown at once', { reason: reason });
            return;
        }
        animate(messages[messages.length - 1], container);
    }

    var jQuery = window.jQuery;
    var hooked = false;
    if (jQuery && typeof jQuery.ajaxPrefilter === 'function') {
        jQuery.ajaxPrefilter(function (options, originalOptions) {
            var data = originalOptions && originalOptions.data;
            if (!data || typeof data !== 'object' || data.action !== ACTION) {
                return;
            }
            info('question sent, waiting for the reply');
            // A new question: the previous reply must be complete first.
            finishCurrent('new question');
            if (typeof options.success !== 'function') {
                warn('the chatbot request has no success callback: not hooked');
                return;
            }

            var originalSuccess = options.success;
            options.success = function (response) {
                var container = null;
                var countBefore = 0;
                try {
                    container = document.getElementById(CONTAINER_ID);
                    if (container) {
                        countBefore = countBotMessages(container);
                    } else {
                        warn('#' + CONTAINER_ID + ' not found');
                    }
                } catch (e) {
                    container = null;
                }

                // The chatbot's own handler always runs, exactly once, unchanged.
                var result = originalSuccess.apply(this, arguments);

                var success = !!(response && response.success === true);
                info('reply received', { success: success });
                if (container && success) {
                    try {
                        handleReply(container, countBefore);
                    } catch (e) {
                        warn('cannot animate the reply');
                        finishCurrent('error');
                    }
                } else if (!success) {
                    info('reply shown at once', { reason: 'error or timeout reply' });
                }
                return result;
            };
        });
        hooked = true;
    } else {
        warn('jQuery.ajaxPrefilter not available: replies will not be animated');
    }

    info('loaded', {
        wordsPerSecond: WORDS_PER_SECOND,
        maxSeconds: MAX_DURATION_MS / 1000,
        hooked: hooked,
        jQuery: jQuery && jQuery.fn ? jQuery.fn.jquery : null,
        wordSegmentation: segmenter ? 'Intl.Segmenter' : 'whitespace fallback',
        reducedMotion: prefersReducedMotion()
    });

    /* Test hooks, only with the "Debug" setting (used by tests/fixture.html). */
    if (DEBUG) {
        window.wpctw = {
            animate: function (message, onDone) {
                return animate(message, message.parentNode, onDone);
            },
            splitUnits: splitUnits,
            finish: finishCurrent
        };
    }
}(window, document));
