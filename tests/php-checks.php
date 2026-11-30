<?php
// PHP checks for WP Cheshire Typewriter. Read-only: options are simulated with
// pre_option_* filters, nothing is written to the database.
// Usage: php -d mysqli.default_port=<DB port> tests/php-checks.php <WordPress root>
// The DB port is needed only when the database is not on the default port.

define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
require rtrim( $argv[1], '/\\' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

$failures = 0;
function check( $ok, $name, $detail = '' ) {
    global $failures;
    if ( ! $ok ) {
        $failures++;
    }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' — ' . $detail : '' ) . "\n";
}

$active = is_plugin_active( 'wp-cheshire-typewriter/wp-cheshire-typewriter.php' );
echo 'Plugin active on the site: ' . ( $active ? 'yes' : 'no (included for the checks only)' ) . "\n";
echo 'Chatbot version: ' . ( defined( 'CHESHIRE_CAT_VERSION' ) ? CHESHIRE_CAT_VERSION : 'not loaded' ) . "\n";
if ( ! function_exists( 'wpctw_speeds' ) ) {
    require WP_PLUGIN_DIR . '/wp-cheshire-typewriter/wp-cheshire-typewriter.php';
}

/** Simulate stored option values without touching the database. */
$simulated = array();
function simulate( $name, $value ) {
    global $simulated;
    $simulated[ $name ] = $value;
    remove_all_filters( "pre_option_{$name}" );
    if ( false === $value ) {
        // Missing option: get_option() returns the default passed by the caller.
        add_filter( "pre_option_{$name}", function ( $pre, $option, $default ) {
            return $default;
        }, 10, 3 );
    } elseif ( null !== $value ) {
        add_filter( "pre_option_{$name}", function () use ( $name ) {
            global $simulated;
            return $simulated[ $name ];
        } );
    }
}

// Defaults: what get_option returns when nothing is stored.
foreach ( array( 'wpctw_enabled', 'wpctw_speed', 'wpctw_max_seconds' ) as $opt ) {
    simulate( $opt, false );
}
check( false === wpctw_is_enabled(), 'missing enabled option means off' );
check( 'normal' === wpctw_speed(), 'missing speed falls back to normal' );
check( 8 === wpctw_max_seconds(), 'missing max seconds falls back to 8' );

// Corrupted stored values.
simulate( 'wpctw_enabled', 'yes' );
check( false === wpctw_is_enabled(), 'enabled other than "1" is off' );
simulate( 'wpctw_speed', 'warp' );
check( 'normal' === wpctw_speed(), 'unknown stored speed falls back' );
simulate( 'wpctw_max_seconds', '99' );
check( 8 === wpctw_max_seconds(), 'out-of-range stored seconds fall back' );
simulate( 'wpctw_speed', array( 'fast' ) );
check( 'normal' === wpctw_speed(), 'array stored speed falls back' );

// Sanitizers.
check( '1' === wpctw_sanitize_checkbox( '1' ), 'enabled "1" stays on' );
check( '0' === wpctw_sanitize_checkbox( null ), 'unticked checkbox (null) is off' );
check( '0' === wpctw_sanitize_checkbox( 'on' ), 'unexpected checkbox value is off' );
check( '0' === wpctw_sanitize_checkbox( array( '1' ) ), 'array checkbox value is off' );

simulate( 'wpctw_speed', 'slow' );
check( 'fast' === wpctw_sanitize_speed( 'fast' ), 'valid speed accepted' );
check( 'slow' === wpctw_sanitize_speed( '<script>' ), 'invalid speed keeps previous value' );
check( 'slow' === wpctw_sanitize_speed( array( 'fast' ) ), 'array speed keeps previous value' );

simulate( 'wpctw_max_seconds', 12 );
foreach ( array( '1' => 1, '8' => 8, '30' => 30, ' 15 ' => 15 ) as $in => $out ) {
    check( $out === wpctw_sanitize_max_seconds( (string) $in ), "max seconds " . json_encode( (string) $in ) . " accepted as {$out}" );
}
foreach ( array( '0', '31', '-5', '2.5', 'abc', '', '1e1' ) as $bad ) {
    check( 12 === wpctw_sanitize_max_seconds( $bad ), 'max seconds ' . json_encode( $bad ) . ' rejected, previous kept' );
}
check( 12 === wpctw_sanitize_max_seconds( array( 5 ) ), 'array max seconds rejected' );
$errors = wp_list_pluck( get_settings_errors( 'wpctw_settings' ), 'code' );
check( count( $errors ) === count( array_unique( $errors ) ), 'each settings error added once', implode( ', ', $errors ) );

// Script loading.
function reset_scripts() {
    $GLOBALS['wp_scripts'] = new WP_Scripts();
    wp_default_scripts( $GLOBALS['wp_scripts'] );
}
function chatbot_enqueued() {
    wp_enqueue_script( 'cheshire-chat-js', 'https://example.invalid/chat.js', array( 'jquery' ), '2.0.3', true );
}

simulate( 'wpctw_enabled', '1' );
simulate( 'wpctw_speed', 'fast' );
simulate( 'wpctw_max_seconds', 5 );
simulate( 'cheshire_plugin_enable_websocket', 'off' );

reset_scripts();
wpctw_maybe_enqueue_script();
check( ! wp_script_is( 'wpctw-typewriter', 'enqueued' ), 'not loaded without the chatbot' );

simulate( 'wpctw_debug', false );
check( false === wpctw_is_debug(), 'missing debug option means off (even with WP_DEBUG ' . var_export( WP_DEBUG, true ) . ')' );
simulate( 'wpctw_debug', 'yes' );
check( false === wpctw_is_debug(), 'debug other than "1" is off' );

reset_scripts();
chatbot_enqueued();
simulate( 'wpctw_debug', false );
wpctw_maybe_enqueue_script();
check( wp_script_is( 'wpctw-typewriter', 'enqueued' ), 'loaded with the chatbot' );
$inline = implode( '', (array) wp_scripts()->get_data( 'wpctw-typewriter', 'before' ) );
check( 'window.wpctwConfig = {"wordsPerSecond":35,"maxSeconds":5,"debug":false};' === $inline, 'config has numbers and nothing else, debug off by default', $inline );
check( WPCTW_VERSION === wp_scripts()->registered['wpctw-typewriter']->ver, 'script version matches the plugin version (cache busting)', WPCTW_VERSION );

reset_scripts();
chatbot_enqueued();
simulate( 'wpctw_debug', '1' );
wpctw_maybe_enqueue_script();
$inline = implode( '', (array) wp_scripts()->get_data( 'wpctw-typewriter', 'before' ) );
check( false !== strpos( $inline, '"debug":true' ), 'debug option reaches the script', $inline );
simulate( 'wpctw_debug', false );

reset_scripts();
chatbot_enqueued();
wpctw_maybe_enqueue_script();
check( array( 'jquery' ) === wp_scripts()->registered['wpctw-typewriter']->deps, 'depends only on jquery' );
wpctw_maybe_enqueue_script();
$inline2 = (array) wp_scripts()->get_data( 'wpctw-typewriter', 'before' );
check( 1 === count( array_filter( $inline2 ) ), 'second call (wp_footer) does not duplicate the config' );

reset_scripts();
chatbot_enqueued();
simulate( 'cheshire_plugin_enable_websocket', 'on' );
wpctw_maybe_enqueue_script();
check( ! wp_script_is( 'wpctw-typewriter', 'enqueued' ), 'not loaded with WebSocket on' );
simulate( 'cheshire_plugin_enable_websocket', 'off' );

reset_scripts();
chatbot_enqueued();
simulate( 'wpctw_enabled', '0' );
wpctw_maybe_enqueue_script();
check( ! wp_script_is( 'wpctw-typewriter', 'enqueued' ), 'not loaded when the effect is off' );

// Settings fields render escaped values from a corrupted store.
simulate( 'wpctw_enabled', '1' );
simulate( 'wpctw_speed', '"><script>x</script>' );
simulate( 'wpctw_max_seconds', '"><b>' );
ob_start();
wpctw_render_enabled_field();
wpctw_render_speed_field();
wpctw_render_max_seconds_field();
$html = ob_get_clean();
check( false === strpos( $html, '<script>' ) && false === strpos( $html, '<b>' ), 'fields never echo stored values unescaped' );
check( false !== strpos( $html, 'value="normal"  selected' ) || false !== strpos( $html, "value=\"normal\" selected='selected'" ), 'corrupted speed shows normal as selected' );
check( false !== strpos( $html, 'value="8"' ), 'corrupted seconds show 8' );
check( false !== strpos( $html, "checked='checked'" ), 'enabled checkbox ticked' );

echo "\n" . ( $failures ? "{$failures} FAILED" : 'ALL PASSED' ) . "\n";
exit( $failures ? 1 : 0 );
