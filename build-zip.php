<?php
/**
 * Build an installable WP Cheshire Typewriter ZIP from the command line.
 *
 * Usage: php build-zip.php
 */

if ( PHP_SAPI !== 'cli' ) {
    http_response_code( 403 );
    exit( 'This script can only run from the command line.' );
}

if ( ! class_exists( 'ZipArchive' ) ) {
    fwrite( STDERR, "The PHP zip extension (ZipArchive) is required.\n" );
    exit( 1 );
}

$wpctw_root = __DIR__;
// An explicit file list keeps Git metadata, tests, build scripts and local notes out.
$wpctw_files = array(
    'wp-cheshire-typewriter.php',
    'uninstall.php',
    'assets/js/typewriter.js',
    'README.md',
    'LICENSE',
);
foreach ( $wpctw_files as $wpctw_file ) {
    if ( ! is_file( $wpctw_root . '/' . $wpctw_file ) || ! is_readable( $wpctw_root . '/' . $wpctw_file ) ) {
        fwrite( STDERR, "Required file is missing or unreadable: {$wpctw_file}\n" );
        exit( 1 );
    }
}

$wpctw_header = file_get_contents( $wpctw_root . '/wp-cheshire-typewriter.php' );
if ( ! preg_match( '/^\s*\*\s*Version:\s*([0-9][0-9A-Za-z.+-]*)\s*$/m', $wpctw_header, $wpctw_match ) ) {
    fwrite( STDERR, "Cannot read the version from the plugin header.\n" );
    exit( 1 );
}
if ( ! preg_match( "/define\\(\\s*'WPCTW_VERSION',\\s*'" . preg_quote( $wpctw_match[1], '/' ) . "'\\s*\\)/", $wpctw_header ) ) {
    fwrite( STDERR, "The header version and WPCTW_VERSION differ. Update both before building.\n" );
    exit( 1 );
}

$wpctw_dist = $wpctw_root . '/dist';
if ( ! is_dir( $wpctw_dist ) && ! mkdir( $wpctw_dist, 0775, true ) ) {
    fwrite( STDERR, "Cannot create the dist directory.\n" );
    exit( 1 );
}

$wpctw_output = $wpctw_dist . '/wp-cheshire-typewriter-' . $wpctw_match[1] . '.zip';
$wpctw_zip = new ZipArchive();
// Rebuilding a version replaces only its generated ZIP in dist/.
$wpctw_result = $wpctw_zip->open( $wpctw_output, ZipArchive::CREATE | ZipArchive::OVERWRITE );
if ( true !== $wpctw_result ) {
    fwrite( STDERR, "Cannot create the ZIP archive (error {$wpctw_result}).\n" );
    exit( 1 );
}

foreach ( $wpctw_files as $wpctw_file ) {
    if ( ! $wpctw_zip->addFile( $wpctw_root . '/' . $wpctw_file, 'wp-cheshire-typewriter/' . $wpctw_file ) ) {
        $wpctw_zip->close();
        fwrite( STDERR, "Build failed while adding {$wpctw_file}. Do not use the incomplete archive.\n" );
        exit( 1 );
    }
}

if ( ! $wpctw_zip->close() ) {
    fwrite( STDERR, "Build failed while saving the archive. Do not use the incomplete archive.\n" );
    exit( 1 );
}

fwrite( STDOUT, "Created: {$wpctw_output}\n" );
fwrite( STDOUT, "Upload this ZIP through Plugins > Add New Plugin > Upload Plugin.\n" );
