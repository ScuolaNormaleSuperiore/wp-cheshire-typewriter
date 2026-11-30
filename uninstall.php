<?php
/**
 * Remove this plugin's settings when deleted through WordPress.
 * Cheshire Cat Chatbot options and chat history are never touched.
 *
 * @package WPCheshireTypewriter
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'wpctw_enabled' );
delete_option( 'wpctw_speed' );
delete_option( 'wpctw_max_seconds' );
delete_option( 'wpctw_debug' );
