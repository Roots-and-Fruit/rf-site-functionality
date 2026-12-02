<?php
/**
 * Lint assertions. Run with: studio wp eval-file tests/lint-check.php
 *
 * @package Rf_Site_Functionality
 */

require_once dirname( __DIR__ ) . '/includes/class-rf-site-functionality-php-lint.php';

$allowed = array(
	"<?php\nget_bloginfo( 'name' );\n",
	"<?php\nrequire_once ABSPATH . 'wp-admin/includes/image.php';\n",
	"<?php\nrequire_once( ABSPATH . 'wp-admin/includes/file.php' );\n",
	"<?php\ninclude_once ABSPATH . 'wp-admin/includes/media.php';\n",
	"<?php\ninclude_once ( ABSPATH . 'wp-admin/includes/plugin.php' );\n",
	"<?php\nrequire_once ABSPATH . \"wp-admin/includes/upgrade.php\";\n",
	"<?php\nrequire_once ABSPATH . 'wp-includes/block-supports/layout.php';\n",
	"<?php\nrequire_once ABSPATH . WPINC . '/kses.php';\n",
	"<?php\ninclude_once( \\ABSPATH . \\WPINC . '/formatting.php' );\n",
	"<?php\nif ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {\n\trequire_once ABSPATH . 'wp-admin/includes/image.php';\n}\n",
);

$rejected = array(
	"<?php\neval( '1' );\n",
	"<?php\neval ( '1' );\n",
	"<?php\nassert( 1 );\n",
	"<?php\ninclude 'a.php';\n",
	"<?php\necho `ls`;\n",
	"<?php\nrequire ABSPATH . 'wp-admin/includes/image.php';\n",
	"<?php\ninclude ABSPATH . 'wp-admin/includes/image.php';\n",
	"<?php\nrequire_once ABSPATH . 'wp-admin/includes/../../wp-config.php';\n",
	"<?php\nrequire_once ABSPATH . WPINC . '/../wp-config.php';\n",
	"<?php\nrequire_once ABSPATH . 'wp-admin/includes/' . \$file;\n",
	"<?php\nrequire_once ABSPATH . \"wp-admin/includes/\$file.php\";\n",
	"<?php\nrequire_once ABSPATH . 'wp-content/uploads/shell.php';\n",
	"<?php\nrequire_once WP_CONTENT_DIR . '/mu-plugins/foo.php';\n",
	"<?php\nrequire_once WP_PLUGIN_DIR . '/foo/bar.php';\n",
	"<?php\nrequire_once 'wp-admin/includes/image.php';\n",
	"<?php\nrequire_once ABSPATH . '/wp-admin/includes/image.php';\n",
	"<?php\nrequire_once ABSPATH . WPINC . 'kses.php';\n",
	"<?php\nrequire_once ABSPATH . 'wp-admin/includes/image.txt';\n",
	"<?php\nrequire_once ( ( ABSPATH . 'wp-admin/includes/image.php' ) );\n",
	"<?php\nrequire_once ABSPATH . 'wp-admin/includes/image.php' ?>",
	"<?php\nfoo( require_once ABSPATH . 'wp-admin/includes/image.php' );\n",
);

foreach ( $allowed as $sample ) {
	$res = Rf_Site_Functionality_Php_Lint::check( $sample );
	if ( true !== $res ) {
		$msg = is_wp_error( $res ) ? $res->get_error_message() : 'non-true result';
		fwrite( STDERR, "rejected allowed sample ({$msg}): {$sample}\n" );
		exit( 1 );
	}
}

foreach ( $rejected as $sample ) {
	$bad = Rf_Site_Functionality_Php_Lint::check( $sample );
	if ( ! is_wp_error( $bad ) || 'dangerous_function' !== $bad->get_error_code() ) {
		fwrite( STDERR, "accepted disallowed sample: {$sample}\n" );
		exit( 1 );
	}
}

exit( 0 );
