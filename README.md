# WP Cheshire Typewriter

Optional typewriter effect for Cheshire Cat Chatbot: bot replies received over
HTTP appear progressively instead of all at once. Off by default, with three
speeds and a maximum duration; respects reduced-motion settings. It does not
shorten the wait for the answer and does not modify the chatbot plugin.

This is a companion plugin. It adds one small script next to the chatbot's own
script and never edits Cheshire Cat Chatbot files, options or stored chat history.

## Why a simulated effect instead of streaming

Cheshire Cat Chatbot can already stream tokens over WebSocket. Streaming shows
text while the model is still generating it, so any server-side check that runs
on the completed reply (for example a Cat hook such as `before_cat_sends_message`)
runs after the user has already seen the text. With WebSocket enabled, the
chatbot also exposes the Cat credentials to the browser.

This plugin keeps the HTTP path: the full reply is received (and checked by
whatever runs server-side), then revealed progressively in the browser. It
mimics the look of streaming without its security trade-offs, but it does not
reduce waiting time: the first word appears only when the full reply has
arrived.

| | WebSocket streaming | Typewriter effect |
| --- | --- | --- |
| First visible word | as soon as it is generated | when the full reply has arrived |
| Perceived wait | shorter | unchanged |
| Server-side checks on the completed reply | bypassed for what is already shown | respected |
| Cat credentials in the browser | exposed | not exposed |

With WebSocket enabled the plugin does not load its script at all, and the
settings page says so.

## Requirements

- WordPress 5.8 or later and PHP 7.4 or later.
- Cheshire Cat Chatbot with **Enable WebSocket** turned off (HTTP mode). Hook
  points verified against version 2.0.3.
- The jQuery bundled with WordPress (the chatbot already depends on it). No other
  JavaScript library is added.

## Installation

1. Place the `wp-cheshire-typewriter` folder in `wp-content/plugins/`, or upload
   the ZIP from **Plugins → Add New Plugin → Upload Plugin**.
2. Activate **WP Cheshire Typewriter**.
3. Open **Settings → Cheshire Typewriter**, enable the effect and save.

## Build an installable ZIP

With PHP CLI and the `zip` extension (`ZipArchive`), from this folder run:

```shell
php build-zip.php
```

The script reads the version from the plugin header and creates
`dist/wp-cheshire-typewriter-<version>.zip`, with one top-level
`wp-cheshire-typewriter/` folder containing only the runtime files, `README.md`
and `LICENSE`. Git files, the build script, `tests/`, planning notes and other
local files are excluded. The script runs from the command line only.

## Configuration

| Setting | Option | Default | Values |
| --- | --- | --- | --- |
| Enable typewriter effect | `wpctw_enabled` | off | on / off |
| Speed | `wpctw_speed` | normal | slow, normal, fast |
| Maximum duration | `wpctw_max_seconds` | 8 | whole number of seconds, 1–30 |
| Debug: log to the browser console | `wpctw_debug` | off | on / off |

- A missing or invalid value falls back to its default; the effect is off unless
  explicitly enabled, including after updates.
- Turning the effect off keeps the chosen speed and duration for later.
- Only the pacing values and the debug flag are passed to the browser.

### Debug logging

With **Debug** on (and the effect enabled, otherwise the script is not loaded),
the browser console shows `[wp-cheshire-typewriter]` messages:

| Message | Details |
| --- | --- |
| `loaded` | settings read: words per second, maximum seconds, whether the hook is installed, jQuery version, word segmentation in use, reduced-motion preference |
| `question sent, waiting for the reply` | a chatbot HTTP request was seen |
| `reply received` | whether the reply was successful |
| `typing started` | words, text nodes, hidden related-link blocks, planned duration, whether the maximum duration applies |
| `typing finished` | reason (`completed`, `send button`, `enter key`, `suggested question`, `chat closed`, `chat reset`, `tab hidden`, `new question`, `next reply`, `message removed`, `error`), elapsed time, words shown before the end |
| `reply shown at once` | reason: reduced motion, hidden tab, unsupported browser, error or timeout reply, no text to animate |
| warnings | a chatbot detail the hook relies on was not found |

Reply text is never logged. Keep the setting off in production.

### Pacing

Speeds are words per second: slow 10, normal 20, fast 35 (initial values, to be
confirmed visually). For each reply:

```text
duration = min(words / speed, maximum duration)
```

Text is revealed in small groups based on elapsed time, so short replies finish
early and long replies speed up to respect the maximum. There is no delay
before the animation starts and no "show all" button.

## How it works

### Loading

The plugin enqueues `assets/js/typewriter.js` (footer, depending only on
`jquery`) when the effect is enabled, WebSocket is off and the chatbot script
`cheshire-chat-js` is already enqueued. It checks on `wp_enqueue_scripts` and
`admin_enqueue_scripts` at priority 100, after the chatbot (priority 99), and
again on `wp_footer` at priority 5, because the `[cheshire_chat]` shortcode can
enqueue the chatbot late, while the page is being rendered. It does not declare
`cheshire-chat-js` as a dependency, which would load the chatbot on pages that
do not use it. Pages without the chatbot receive no extra script.

Settings reach the script as a `wpctwConfig` object printed with
`wp_add_inline_script` and `wp_json_encode`: speed (words per second), maximum
duration (seconds) and the **Debug** setting as a boolean. No URL,
token, nonce or other site data is passed.

### Hooking the chatbot

The chatbot's `assets/js/chat.js` runs inside a
`jQuery(document).ready(function ($) { ... })` closure: its functions
(`displayMessage`, `sanitizeHTML`, `scrollToBottom`) are private and cannot be
called or replaced from outside, and it emits no custom events. It does,
however, use the page's global jQuery, and every `$.ajax` call goes through the
prefilters registered on it. The plugin hooks in there:

1. A `jQuery.ajaxPrefilter` inspects each AJAX request and ignores all except
   those with `action: 'cheshire_plugin_ajax'` (the question sent to the bot).
   Welcome message, reset, context and history requests use other actions and
   are never touched.
2. For that request it wraps the `success` callback. The wrapper counts the
   `.bot-message` elements in `#cheshire-chat-messages`, then calls the original
   callback, which sanitizes the reply, appends
   `<div class="bot-message"><p>…</p></div>` synchronously and saves the history.
3. If `response.success === true` and exactly one new `.bot-message` appeared,
   the wrapper empties that message's text nodes and starts the animation.
   Errors and the chatbot's timeout reply (`success: false`) are not animated.
4. Appending and emptying happen in the same JavaScript task, before the browser
   paints, so the full text never flashes.

The animation works on the DOM that the chatbot has already sanitized: it only
reveals existing text nodes, one segment at a time. It never builds HTML from
partial strings, so links, line breaks, formatting and sources stay exactly as
the chatbot rendered them, and no new unsanitized HTML path is introduced.
Segments come from `Intl.Segmenter` (word granularity) where available, with a
whitespace-based fallback, so accents, emoji and languages without spaces are
never split mid-character.

### What is animated

| Message | Behaviour |
| --- | --- |
| New bot reply received over HTTP | animated |
| Related links block (`.cheshire-related-links`) at the end of a reply | hidden while the text is revealed, then shown at once |
| Welcome message, restored history, user messages | shown at once |
| Errors and timeout message | shown at once |
| Any reply when `prefers-reduced-motion: reduce` is set | shown at once |
| Any reply when WebSocket is enabled | untouched (script not loaded) |
| Reply replaced by a server-side check (sent as a normal reply) | animated like any other bot reply |

### Lifecycle

- The stored history (`localStorage`) already holds the complete reply and is
  never changed; reloading or reopening shows full text without replaying.
- Sending a new question, closing the widget or hiding the browser tab completes
  the running animation immediately.
- Resetting the chat completes the reply and stops the animation before the
  chatbot clears the window. If the message is removed in any other way, the
  animation stops at the next frame; no timer keeps writing to a removed element.
- During the animation the chat scrolls only if the user is already near the
  bottom.
- If anything fails during the animation, the full reply is shown at once.

### Accessibility

Reduced-motion preferences disable the animation. The chat container has no live
region and the plugin does not add one, so screen readers do not receive
repeated partial announcements.

## Safe degradation and chatbot updates

The hook depends on these chatbot details:

| Chatbot detail | Used for |
| --- | --- |
| Script handle `cheshire-chat-js` | conditional loading |
| AJAX action `cheshire_plugin_ajax` sent with `$.ajax` and a `success` callback | recognising bot replies |
| Container `#cheshire-chat-messages` and class `bot-message` | finding the new reply |
| `response.success` flag | excluding errors and timeouts |
| Class `cheshire-related-links` (related link buttons appended to the reply) | keeping the buttons out of the animation |

If a future chatbot version changes any of them, the plugin finds nothing to hook
and replies appear as usual, without JavaScript errors. If only the related links
class changes, the buttons are typed along with the text instead of appearing at
the end: cosmetic, not harmful. A console warning is
printed only when the **Debug** setting is on.

After every Cheshire Cat Chatbot update, check the table above against the new
`chat.js` and `cheshire-cat-chatbot.php`, then verify that the effect still works
when enabled and that the chat is unchanged when it is disabled.

### Quick manual check

On a page that shows the chatbot (HTTP mode), open the browser console and look
for `cheshire_ajax_object`: if it is undefined the chatbot is not loaded on that
page; if `cheshire_ajax_object.enable_websocket` is `on`, replies bypass `$.ajax`
and the plugin will not act.

## Development checks

`tests/fixture.html` (not included in the ZIP) exercises the script without a
Cat: segmentation, final markup identical to the original, related links hidden
until the end, pacing and the maximum duration, interruption, removal of the
message, and the hook with a simulated chatbot request. It loads the jQuery
bundled with the WordPress install the plugin sits in.

Open it in a browser from the plugin folder inside a WordPress install and click
**Run automated checks**, or append `?autorun=1` to the URL. The result is shown
on the page and in its title (`DONE PASS` or `DONE FAIL`). The fixture enables
the debug hooks (`window.wpctw`), which on a real site exist only while the
**Debug** setting is on.

The same fixture can run unattended in headless Chrome (Node 22 or later):

```shell
node tests/run-fixture.mjs "<path to chrome>" "file:///<plugin path>/tests/fixture.html?autorun=1" "<empty temp dir>"
```

It prints the results, the first console lines, and checks that no reply text
reaches the console.

`tests/php-checks.php` loads a local WordPress and checks defaults, validation,
escaping and conditional loading. It is read-only: options are simulated with
`pre_option_*` filters.

```shell
php -d mysqli.default_port=<DB port> tests/php-checks.php "<WordPress root>"
```

## Scope and limitations

- It does not reduce generation time or the wait before the first word.
- It does not animate WebSocket streaming and does not change WebSocket or
  timeout behaviour.
- It does not modify the Cat, the chatbot plugin, server-side checks or the
  stored chat history.
- In a background tab, browsers throttle timers; the reply is completed when the
  tab becomes hidden.
- There is no custom table, external service or tracking. The only stored data
  are the four `wpctw_*` options.

## Deactivation and removal

Untick **Enable typewriter effect** to turn the effect off. Deactivate the plugin
to remove the script entirely; the chatbot then behaves exactly as without it.
Settings are kept on deactivation and removed by `uninstall.php` when the plugin
is deleted through WordPress. Chatbot options are never changed.

If an official Cheshire Cat Chatbot release adds an equivalent built-in option,
enable that and deactivate this plugin to avoid a double animation.

## Changelog

### 0.2.1

- Documentation: how to run the browser and PHP development checks unattended.
- No change to the plugin code or settings.

### 0.2.0

- New **Debug** setting (off by default): logs settings, typing start and end
  with the reason, and why a reply is shown at once. Reply text is never logged.
- Console warnings now depend on this setting instead of `WP_DEBUG`.

### 0.1.0

- First version: optional typewriter effect for HTTP replies, three speeds,
  maximum duration, related links shown at the end, reduced-motion support.

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).
