<?php
/**
 * Plugin Name: WP Cheshire Typewriter
 * Description: Optional typewriter effect for Cheshire Cat Chatbot replies received over HTTP. Off by default; it does not shorten the wait for the answer.
 * Version: 0.2.1
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * License: GPL-3.0-or-later
 * Text Domain: wp-cheshire-typewriter
 */

defined( 'ABSPATH' ) || exit;

define( 'WPCTW_VERSION', '0.2.1' );
define( 'WPCTW_SCRIPT_HANDLE', 'wpctw-typewriter' );
/** Script handle registered by Cheshire Cat Chatbot. */
define( 'WPCTW_CHATBOT_HANDLE', 'cheshire-chat-js' );
define( 'WPCTW_DEFAULT_SPEED', 'normal' );
define( 'WPCTW_DEFAULT_MAX_SECONDS', 8 );
define( 'WPCTW_MIN_MAX_SECONDS', 1 );
define( 'WPCTW_MAX_MAX_SECONDS', 30 );

/**
 * Speed presets in words per second.
 *
 * @return array<string,int>
 */
function wpctw_speeds() {
    return array(
        'slow'   => 10,
        'normal' => 20,
        'fast'   => 35,
    );
}

/** Human-readable labels for the speed presets. */
function wpctw_speed_labels() {
    return array(
        'slow'   => __( 'Slow', 'wp-cheshire-typewriter' ),
        'normal' => __( 'Normal', 'wp-cheshire-typewriter' ),
        'fast'   => __( 'Fast', 'wp-cheshire-typewriter' ),
    );
}

/*
 * Validation. Each function returns the valid value, or false when invalid,
 * so the same rules apply to stored and submitted values.
 */

/** @return string|false */
function wpctw_valid_speed( $value ) {
    return ( is_string( $value ) && array_key_exists( $value, wpctw_speeds() ) ) ? $value : false;
}

/** @return int|false Whole seconds within the allowed range. */
function wpctw_valid_max_seconds( $value ) {
    if ( ! is_scalar( $value ) ) {
        return false;
    }
    return filter_var( $value, FILTER_VALIDATE_INT, array(
        'options' => array(
            'min_range' => WPCTW_MIN_MAX_SECONDS,
            'max_range' => WPCTW_MAX_MAX_SECONDS,
        ),
    ) );
}

/*
 * Current settings, with safe fallbacks for missing or corrupted values.
 */

/** The effect is on only when explicitly enabled. */
function wpctw_is_enabled() {
    return '1' === get_option( 'wpctw_enabled', '0' );
}

/** Console logging is on only when explicitly enabled. */
function wpctw_is_debug() {
    return '1' === get_option( 'wpctw_debug', '0' );
}

function wpctw_speed() {
    $speed = wpctw_valid_speed( get_option( 'wpctw_speed', WPCTW_DEFAULT_SPEED ) );
    return false === $speed ? WPCTW_DEFAULT_SPEED : $speed;
}

function wpctw_max_seconds() {
    $seconds = wpctw_valid_max_seconds( get_option( 'wpctw_max_seconds', WPCTW_DEFAULT_MAX_SECONDS ) );
    return false === $seconds ? WPCTW_DEFAULT_MAX_SECONDS : $seconds;
}

/** True when Cheshire Cat Chatbot streams replies over WebSocket, bypassing HTTP. */
function wpctw_chatbot_uses_websocket() {
    return 'on' === get_option( 'cheshire_plugin_enable_websocket', 'off' );
}

/*
 * Sanitization callbacks for the Settings API.
 */

/**
 * Add a settings error once per request.
 *
 * WordPress can run a sanitize callback twice when an option is saved for the
 * first time (update_option() falls back to add_option()), which would
 * otherwise show the same notice twice.
 */
function wpctw_add_error_once( $code, $message ) {
    static $added = array();
    if ( isset( $added[ $code ] ) ) {
        return;
    }
    $added[ $code ] = true;
    add_settings_error( 'wpctw_settings', $code, $message );
}

/** An unticked checkbox is not submitted at all, so anything but '1' means off. */
function wpctw_sanitize_checkbox( $value ) {
    return '1' === $value || 1 === $value || true === $value ? '1' : '0';
}

/** Invalid submissions keep the previous valid value. */
function wpctw_sanitize_speed( $value ) {
    $speed = wpctw_valid_speed( $value );
    if ( false === $speed ) {
        wpctw_add_error_once(
            'wpctw_invalid_speed',
            __( 'Choose one of the available speeds. The previous speed has been kept.', 'wp-cheshire-typewriter' )
        );
        return wpctw_speed();
    }
    return $speed;
}

/** Invalid submissions keep the previous valid value. */
function wpctw_sanitize_max_seconds( $value ) {
    $seconds = wpctw_valid_max_seconds( $value );
    if ( false === $seconds ) {
        wpctw_add_error_once(
            'wpctw_invalid_max_seconds',
            sprintf(
                /* translators: 1: minimum seconds, 2: maximum seconds. */
                __( 'Enter a whole number of seconds from %1$d to %2$d. The previous maximum duration has been kept.', 'wp-cheshire-typewriter' ),
                WPCTW_MIN_MAX_SECONDS,
                WPCTW_MAX_MAX_SECONDS
            )
        );
        return wpctw_max_seconds();
    }
    return $seconds;
}

/*
 * Settings page.
 */

function wpctw_register_settings() {
    register_setting( 'wpctw_settings', 'wpctw_enabled', array(
        'type'              => 'string',
        'default'           => '0',
        'sanitize_callback' => 'wpctw_sanitize_checkbox',
        'show_in_rest'      => false,
    ) );
    register_setting( 'wpctw_settings', 'wpctw_debug', array(
        'type'              => 'string',
        'default'           => '0',
        'sanitize_callback' => 'wpctw_sanitize_checkbox',
        'show_in_rest'      => false,
    ) );
    register_setting( 'wpctw_settings', 'wpctw_speed', array(
        'type'              => 'string',
        'default'           => WPCTW_DEFAULT_SPEED,
        'sanitize_callback' => 'wpctw_sanitize_speed',
        'show_in_rest'      => false,
    ) );
    register_setting( 'wpctw_settings', 'wpctw_max_seconds', array(
        'type'              => 'integer',
        'default'           => WPCTW_DEFAULT_MAX_SECONDS,
        'sanitize_callback' => 'wpctw_sanitize_max_seconds',
        'show_in_rest'      => false,
    ) );

    add_settings_section( 'wpctw_effect', '', '__return_false', 'wp-cheshire-typewriter' );
    add_settings_field(
        'wpctw_enabled',
        __( 'Typewriter effect', 'wp-cheshire-typewriter' ),
        'wpctw_render_enabled_field',
        'wp-cheshire-typewriter',
        'wpctw_effect',
        array( 'label_for' => 'wpctw_enabled' )
    );
    add_settings_field(
        'wpctw_speed',
        __( 'Speed', 'wp-cheshire-typewriter' ),
        'wpctw_render_speed_field',
        'wp-cheshire-typewriter',
        'wpctw_effect',
        array( 'label_for' => 'wpctw_speed' )
    );
    add_settings_field(
        'wpctw_max_seconds',
        __( 'Maximum duration (seconds)', 'wp-cheshire-typewriter' ),
        'wpctw_render_max_seconds_field',
        'wp-cheshire-typewriter',
        'wpctw_effect',
        array( 'label_for' => 'wpctw_max_seconds' )
    );
    add_settings_field(
        'wpctw_debug',
        __( 'Debug', 'wp-cheshire-typewriter' ),
        'wpctw_render_debug_field',
        'wp-cheshire-typewriter',
        'wpctw_effect',
        array( 'label_for' => 'wpctw_debug' )
    );
}
add_action( 'admin_init', 'wpctw_register_settings' );

function wpctw_render_enabled_field() {
    printf(
        '<input type="checkbox" id="wpctw_enabled" name="wpctw_enabled" value="1" aria-describedby="wpctw_enabled_description" %s> ',
        checked( wpctw_is_enabled(), true, false )
    );
    echo '<label for="wpctw_enabled">';
    esc_html_e( 'Enable typewriter effect', 'wp-cheshire-typewriter' );
    echo '</label><p class="description" id="wpctw_enabled_description">';
    esc_html_e( 'Reveals bot replies progressively after they have been received in full. It does not reduce the chatbot\'s waiting time. Visitors who prefer reduced motion always see replies at once.', 'wp-cheshire-typewriter' );
    echo '</p>';
}

function wpctw_render_speed_field() {
    $current = wpctw_speed();
    $speeds  = wpctw_speeds();
    echo '<select id="wpctw_speed" name="wpctw_speed" aria-describedby="wpctw_speed_description">';
    foreach ( wpctw_speed_labels() as $key => $label ) {
        printf(
            '<option value="%s" %s>%s</option>',
            esc_attr( $key ),
            selected( $current, $key, false ),
            esc_html( sprintf(
                /* translators: 1: speed name, 2: words per second. */
                __( '%1$s (%2$d words per second)', 'wp-cheshire-typewriter' ),
                $label,
                $speeds[ $key ]
            ) )
        );
    }
    echo '</select><p class="description" id="wpctw_speed_description">';
    esc_html_e( 'Long replies speed up so that they never exceed the maximum duration.', 'wp-cheshire-typewriter' );
    echo '</p>';
}

function wpctw_render_max_seconds_field() {
    printf(
        '<input type="number" id="wpctw_max_seconds" name="wpctw_max_seconds" min="%1$d" max="%2$d" step="1" required class="small-text" value="%3$d" aria-describedby="wpctw_max_seconds_description">',
        (int) WPCTW_MIN_MAX_SECONDS,
        (int) WPCTW_MAX_MAX_SECONDS,
        (int) wpctw_max_seconds()
    );
    echo '<p class="description" id="wpctw_max_seconds_description">';
    printf(
        /* translators: 1: minimum seconds, 2: maximum seconds, 3: default seconds. */
        esc_html__( 'Upper limit for one reply, from %1$d to %2$d seconds. Short replies finish sooner. Default: %3$d seconds.', 'wp-cheshire-typewriter' ),
        (int) WPCTW_MIN_MAX_SECONDS,
        (int) WPCTW_MAX_MAX_SECONDS,
        (int) WPCTW_DEFAULT_MAX_SECONDS
    );
    echo '</p>';
}

function wpctw_render_debug_field() {
    printf(
        '<input type="checkbox" id="wpctw_debug" name="wpctw_debug" value="1" aria-describedby="wpctw_debug_description" %s> ',
        checked( wpctw_is_debug(), true, false )
    );
    echo '<label for="wpctw_debug">';
    esc_html_e( 'Log to the browser console', 'wp-cheshire-typewriter' );
    echo '</label><p class="description" id="wpctw_debug_description">';
    esc_html_e( 'Logs the settings read by the script, when typing starts and ends (and why), and why a reply is shown at once. Reply text is never logged. Works only while the effect is enabled. Keep it off in production.', 'wp-cheshire-typewriter' );
    echo '</p>';
}

function wpctw_add_settings_page() {
    add_options_page(
        'WP Cheshire Typewriter',
        __( 'Cheshire Typewriter', 'wp-cheshire-typewriter' ),
        'manage_options',
        'wp-cheshire-typewriter',
        'wpctw_render_settings_page'
    );
}
add_action( 'admin_menu', 'wpctw_add_settings_page' );

/** Add a shortcut to the settings page in this plugin's action links. */
function wpctw_add_settings_link( $links ) {
    if ( current_user_can( 'manage_options' ) ) {
        array_unshift( $links, sprintf(
            '<a href="%s">%s</a>',
            esc_url( admin_url( 'options-general.php?page=wp-cheshire-typewriter' ) ),
            esc_html__( 'Settings', 'wp-cheshire-typewriter' )
        ) );
    }
    return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'wpctw_add_settings_link' );

function wpctw_render_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }
    echo '<div class="wrap"><h1>WP Cheshire Typewriter</h1>';

    // Pages under Settings already print settings errors and the "saved" notice.
    if ( ! defined( 'CHESHIRE_CAT_VERSION' ) ) {
        echo '<div class="notice notice-warning inline"><p>';
        esc_html_e( 'Cheshire Cat Chatbot does not appear to be active. The effect has nothing to apply to until it is.', 'wp-cheshire-typewriter' );
        echo '</p></div>';
    }
    if ( wpctw_chatbot_uses_websocket() ) {
        echo '<div class="notice notice-info inline"><p>';
        esc_html_e( 'WebSocket is enabled in Cheshire Cat Chatbot: replies are streamed and this effect is not loaded. It works only when the chatbot uses HTTP.', 'wp-cheshire-typewriter' );
        echo '</p></div>';
    }

    // The Settings API supplies the nonce and checks permissions when saving.
    echo '<form action="options.php" method="post">';
    settings_fields( 'wpctw_settings' );
    do_settings_sections( 'wp-cheshire-typewriter' );
    submit_button();
    echo '</form></div>';
}

/*
 * Script loading.
 */

/**
 * Values passed to the browser: only the pacing and a debug flag.
 *
 * @return array{wordsPerSecond:int,maxSeconds:int,debug:bool}
 */
function wpctw_script_config() {
    $speeds = wpctw_speeds();
    return array(
        'wordsPerSecond' => $speeds[ wpctw_speed() ],
        'maxSeconds'     => wpctw_max_seconds(),
        'debug'          => wpctw_is_debug(),
    );
}

/**
 * Enqueue the typewriter script only where the chatbot script is enqueued.
 *
 * Runs on wp_enqueue_scripts and admin_enqueue_scripts after the chatbot
 * (priority 99), and again early in wp_footer because the [cheshire_chat]
 * shortcode can enqueue the chatbot while the page is being rendered.
 * The chatbot handle is deliberately not declared as a dependency: that would
 * load the chatbot on pages that do not use it.
 */
function wpctw_maybe_enqueue_script() {
    if (
        wp_script_is( WPCTW_SCRIPT_HANDLE, 'enqueued' )
        || ! wp_script_is( WPCTW_CHATBOT_HANDLE, 'enqueued' )
        || ! wpctw_is_enabled()
        || wpctw_chatbot_uses_websocket()
    ) {
        return;
    }

    wp_enqueue_script(
        WPCTW_SCRIPT_HANDLE,
        plugins_url( 'assets/js/typewriter.js', __FILE__ ),
        array( 'jquery' ),
        WPCTW_VERSION,
        true
    );
    wp_add_inline_script(
        WPCTW_SCRIPT_HANDLE,
        'window.wpctwConfig = ' . wp_json_encode( wpctw_script_config() ) . ';',
        'before'
    );
}
add_action( 'wp_enqueue_scripts', 'wpctw_maybe_enqueue_script', 100 );
add_action( 'admin_enqueue_scripts', 'wpctw_maybe_enqueue_script', 100 );
// Footer scripts are printed by wp_print_footer_scripts at priority 20.
add_action( 'wp_footer', 'wpctw_maybe_enqueue_script', 5 );
