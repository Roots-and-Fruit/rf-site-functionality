<?php
/**
 * Phase test runner. Exit 1 when any assertion fails.
 *
 * Usage: php tests/run.php 1
 *
 * @package Rf_Site_Functionality
 */

$phase      = isset( $argv[1] ) ? (string) $argv[1] : '';
$root       = dirname( __DIR__ );
$failed     = 0;
$plugin_dir = $root;

require_once $plugin_dir . '/includes/class-rf-site-functionality-snippet-store.php';
require_once $plugin_dir . '/includes/class-rf-site-functionality-snippet-loader.php';
require_once $plugin_dir . '/includes/class-rf-site-functionality-snippet-meta.php';
require_once $plugin_dir . '/includes/class-rf-site-functionality-snippet-migration.php';
require_once $plugin_dir . '/includes/class-rf-site-functionality-snippet-zip.php';
require_once $plugin_dir . '/includes/class-rf-site-functionality-standalone.php';

/**
 * @param bool   $condition Condition.
 * @param string $message   Failure message.
 * @return void
 */
function mc_assert( $condition, $message ) {
	global $failed;
	if ( $condition ) {
		fwrite( STDOUT, "PASS {$message}\n" );
		return;
	}
	$failed++;
	fwrite( STDERR, "FAIL {$message}\n" );
}

/**
 * @return void
 */
function mc_run_phase1() {
	global $failed, $plugin_dir;

$temp = sys_get_temp_dir() . '/rf-site-functionality-phase1-' . getmypid();
if ( is_dir( $temp ) ) {
	mc_rrmdir( $temp );
}
mkdir( $temp, 0755, true );
file_put_contents( $temp . '/index.php', "<?php\n// silence\n" );
file_put_contents( $temp . '/enabled.php', "<?php\nfunction mc_phase1_enabled_marker() { return true; }\n" );
file_put_contents( $temp . '/skipped.disabled.php', "<?php\nfunction mc_phase1_disabled_marker() { return true; }\n" );

$outside = sys_get_temp_dir() . '/rf-site-functionality-outside-' . getmypid() . '.php';
file_put_contents( $outside, "<?php\nfunction mc_phase1_outside_marker() { return true; }\n" );

$loader = new Rf_Site_Functionality_Snippet_Loader( $temp );
$loader->load_snippets();

mc_assert( function_exists( 'mc_phase1_enabled_marker' ), 'enabled php file is included' );
mc_assert( ! function_exists( 'mc_phase1_disabled_marker' ), 'disabled php file is not included' );
mc_assert( ! $loader->store()->is_inside( $outside ), 'path outside the temp dir is rejected' );
mc_assert( ! function_exists( 'mc_phase1_outside_marker' ), 'outside file is not included' );

$child_fatal = mc_phase1_child( 'fatal', $plugin_dir );

mc_assert( 0 !== $child_fatal['exit'], 'fatal child exits non-zero' );
mc_assert( ! is_file( $child_fatal['dir'] . '/boom.php' ), 'fatal snippet is renamed off' );
mc_assert( is_file( $child_fatal['dir'] . '/boom.disabled.php' ), 'fatal snippet has .disabled name' );
$error_note = is_file( $child_fatal['dir'] . '/boom.error.php' ) ? file_get_contents( $child_fatal['dir'] . '/boom.error.php' ) : '';
mc_assert( false !== strpos( $error_note, 'on line' ), 'error sidecar records a line' );
mc_assert( false !== strpos( $error_note, (string) $child_fatal['helper_line'] ), 'error sidecar line is the helper line, not only the snippet file' );

$child_notice = mc_phase1_child( 'notice', $plugin_dir );
mc_assert( 0 === $child_notice['exit'], 'notice child exits 0' );
mc_assert( is_file( $child_notice['dir'] . '/note.php' ), 'notice does not rename the snippet' );

$lint = mc_phase1_lint( $plugin_dir );
mc_assert( 0 === $lint, 'php lint accepts get_bloginfo and rejects eval' );

mc_rrmdir( $temp );
mc_rrmdir( $child_fatal['dir'] );
mc_rrmdir( $child_notice['dir'] );
if ( is_file( $outside ) ) {
	unlink( $outside );
}

if ( $failed > 0 ) {
	fwrite( STDERR, "{$failed} assertion(s) failed\n" );
	exit( 1 );
}
fwrite( STDOUT, "phase 1 ok\n" );
}

/**
 * @param string $mode   fatal or notice.
 * @param string $plugin Plugin directory.
 * @return array{exit: int, dir: string, helper_line: int}
 */
function mc_phase1_child( $mode, $plugin ) {
	$dir = sys_get_temp_dir() . '/rf-site-functionality-phase1-' . $mode . '-' . getmypid();
	if ( is_dir( $dir ) ) {
		mc_rrmdir( $dir );
	}
	mkdir( $dir, 0755, true );
	$helper_line = 0;
	$script      = mc_phase1_child_script( $mode, $plugin, $dir, $helper_line );
	$path        = $dir . '/child.php';
	file_put_contents( $path, $script );
	$php = defined( 'PHP_BINARY' ) ? PHP_BINARY : 'php';
	$spec = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$proc = proc_open( escapeshellarg( $php ) . ' ' . escapeshellarg( $path ), $spec, $pipes );
	if ( ! is_resource( $proc ) ) {
		return array(
			'exit'        => 1,
			'dir'         => $dir,
			'helper_line' => $helper_line,
		);
	}
	fclose( $pipes[0] );
	stream_get_contents( $pipes[1] );
	stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$exit = proc_close( $proc );
	return array(
		'exit'        => $exit,
		'dir'         => $dir,
		'helper_line' => $helper_line,
	);
}

/**
 * @param string $mode        fatal or notice.
 * @param string $plugin      Plugin directory.
 * @param string $dir         Temp dir.
 * @param int    $helper_line Filled with the fatal helper line.
 * @return string
 */
function mc_phase1_child_script( $mode, $plugin, $dir, &$helper_line ) {
	$helper_line = 5;
	$snippet     = 'fatal' === $mode
		? "<?php\nmc_phase1_fatal_helper();\n"
		: "<?php\ntrigger_error( 'mc phase1 notice', E_USER_NOTICE );\n";
	$name        = 'fatal' === $mode ? 'boom.php' : 'note.php';
	file_put_contents( $dir . '/' . $name, $snippet );
	$plugin_export = var_export( $plugin, true );
	$dir_export    = var_export( $dir, true );
	$body          = 'fatal' === $mode
		? "function mc_phase1_fatal_helper() {\n\tmc_phase1_missing_function_xyz();\n}\n"
		: '';
	return "<?php\nrequire_once {$plugin_export} . '/includes/class-rf-site-functionality-snippet-store.php';\nrequire_once {$plugin_export} . '/includes/class-rf-site-functionality-snippet-loader.php';\n{$body}\n\$loader = new Rf_Site_Functionality_Snippet_Loader( {$dir_export} );\n\$loader->load_snippets();\nexit( 0 );\n";
}

/**
 * @param string $plugin Plugin directory.
 * @return int
 */
function mc_phase1_lint( $plugin ) {
	$script = $plugin . '/tests/lint-check.php';
	$cmd    = 'studio wp eval-file ' . escapeshellarg( $script );
	$spec   = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$proc = proc_open( $cmd, $spec, $pipes, dirname( $plugin, 3 ) );
	if ( ! is_resource( $proc ) ) {
		return 1;
	}
	fclose( $pipes[0] );
	stream_get_contents( $pipes[1] );
	$err = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $proc );
	if ( 0 !== $code && '' !== $err ) {
		fwrite( STDERR, $err );
	}
	return $code;
}

/**
 * @param string $dir Directory.
 * @return void
 */
function mc_rrmdir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = scandir( $dir );
	if ( ! is_array( $items ) ) {
		return;
	}
	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$path = $dir . '/' . $item;
		if ( is_dir( $path ) ) {
			mc_rrmdir( $path );
		} else {
			unlink( $path );
		}
	}
	rmdir( $dir );
}

/**
 * @return void
 */
function mc_run_phase2() {
	global $failed, $plugin_dir, $phase;

	$legacy = sys_get_temp_dir() . '/rf-site-functionality-legacy-' . getmypid();
	$dest   = sys_get_temp_dir() . '/rf-site-functionality-dest-' . getmypid();
	mc_rrmdir( $legacy );
	mc_rrmdir( $dest );
	mkdir( $legacy, 0755, true );
	mkdir( $dest, 0755, true );
	file_put_contents( $legacy . '/index.php', "<?php\n// silence\n" );
	file_put_contents( $legacy . '/a.php', "<?php\nfunction mc_phase2_source_body() { return 'source'; }\n" );
	file_put_contents( $legacy . '/b.php', "<?php\nfunction mc_phase2_copied() { return true; }\n" );
	file_put_contents( $legacy . '/only-legacy.php', "<?php\nfunction mc_phase2_legacy_only() { return true; }\n" );
	file_put_contents( $dest . '/a.php', "<?php\nfunction mc_phase2_edited() { return 'edited'; }\n" );
	file_put_contents( $dest . '/only-dest.php', "<?php\nfunction mc_phase2_dest_only() { return true; }\n" );

	if ( ! defined( 'RF_SITE_FUNCTIONALITY_SNIPPETS_DIR' ) ) {
		define( 'RF_SITE_FUNCTIONALITY_SNIPPETS_DIR', $dest );
	}
	$loader = new Rf_Site_Functionality_Snippet_Loader();
	mc_assert( $loader->store()->get_dir() === $dest, 'default loader uses the storage constant' );
	$loader->load_snippets();
	mc_assert( function_exists( 'mc_phase2_dest_only' ), 'storage file is included' );
	mc_assert( ! function_exists( 'mc_phase2_legacy_only' ), 'legacy folder is not the default load path' );

	Rf_Site_Functionality_Snippet_Migration::copy_once( $legacy, $dest );
	$edited = file_get_contents( $dest . '/a.php' );
	mc_assert( false !== strpos( $edited, 'mc_phase2_edited' ), 'second copy leaves the destination edit in place' );
	mc_assert( is_file( $legacy . '/a.php' ), 'source file still exists before verification' );
	mc_assert( is_file( $dest . '/b.php' ), 'missing destination file is copied' );

	Rf_Site_Functionality_Snippet_Migration::delete_verified_sources( $legacy, $dest );
	mc_assert( ! is_file( $legacy . '/a.php' ), 'verified source snippet is removed' );
	mc_assert( is_file( $legacy . '/index.php' ), 'source index.php is kept' );
	mc_assert( false !== strpos( file_get_contents( $dest . '/a.php' ), 'mc_phase2_edited' ), 'destination edit survives verification' );

	$guarded = Rf_Site_Functionality_Snippet_Meta::ensure_guard( "<?php\necho 'ran-after-guard';\n" );
	$guard_file = $dest . '/guarded.php';
	file_put_contents( $guard_file, $guarded );
	$php  = defined( 'PHP_BINARY' ) ? PHP_BINARY : 'php';
	$spec = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$proc = proc_open( escapeshellarg( $php ) . ' ' . escapeshellarg( $guard_file ), $spec, $pipes );
	$out  = '';
	if ( is_resource( $proc ) ) {
		fclose( $pipes[0] );
		$out = stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $proc );
	}
	mc_assert( false === strpos( $out, 'ran-after-guard' ), 'direct request does not run code after the guard' );

	$php_bin = defined( 'PHP_BINARY' ) ? PHP_BINARY : 'php';
	$rerun   = escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $plugin_dir . '/tests/run.php' ) . ' 1';
	$proc1   = proc_open( $rerun, $spec, $pipes1 );
	$code1   = 1;
	if ( is_resource( $proc1 ) ) {
		fclose( $pipes1[0] );
		stream_get_contents( $pipes1[1] );
		stream_get_contents( $pipes1[2] );
		fclose( $pipes1[1] );
		fclose( $pipes1[2] );
		$code1 = proc_close( $proc1 );
	}
	mc_assert( 0 === $code1, 'phase 1 still exits 0' );

	mc_rrmdir( $legacy );
	mc_rrmdir( $dest );

	$from = sys_get_temp_dir() . '/rf-site-functionality-adopt-from-' . getmypid();
	$to   = sys_get_temp_dir() . '/rf-site-functionality-adopt-to-' . getmypid();
	mc_rrmdir( $from );
	mc_rrmdir( $to );
	mkdir( $from, 0755, true );
	file_put_contents( $from . '/safe-mode.key', 'secret' );
	file_put_contents( $from . '/demo.php', "<?php\necho 'demo';\n" );
	mc_assert( Rf_Site_Functionality_Snippet_Migration::adopt_store( $from, $to ), 'adopt moves the previous store' );
	mc_assert( ! is_dir( $from ), 'adopt removes the source directory' );
	mc_assert( 'secret' === file_get_contents( $to . '/safe-mode.key' ), 'adopt keeps the safe-mode key' );
	mc_assert( is_file( $to . '/demo.php' ), 'adopt keeps the snippet' );

	$again = sys_get_temp_dir() . '/rf-site-functionality-adopt-conflict-' . getmypid();
	mc_rrmdir( $again );
	mkdir( $again, 0755, true );
	file_put_contents( $again . '/demo.php', "<?php\necho 'other';\n" );
	mc_assert( ! Rf_Site_Functionality_Snippet_Migration::adopt_store( $again, $to ), 'adopt refuses a different existing file' );
	mc_assert( is_file( $again . '/demo.php' ), 'refused adopt leaves the source' );
	mc_assert( false !== strpos( file_get_contents( $to . '/demo.php' ), 'demo' ), 'refused adopt leaves the destination' );
	mc_rrmdir( $again );
	mc_rrmdir( $to );

	if ( $failed > 0 ) {
		fwrite( STDERR, "{$failed} assertion(s) failed\n" );
		exit( 1 );
	}
	fwrite( STDOUT, "phase 2 ok\n" );
}

/**
 * @return void
 */
function mc_run_phase3() {
	global $failed, $plugin_dir;

	$dir = sys_get_temp_dir() . '/rf-site-functionality-safe-' . getmypid();
	mc_rrmdir( $dir );
	mkdir( $dir, 0755, true );
	file_put_contents( $dir . '/live.php', "<?php\nfunction mc_phase3_live() { return true; }\n" );

	$store = new Rf_Site_Functionality_Snippet_Store( $dir );
	$key   = $store->ensure_key();

	$store->maybe_disable( 'wrong-secret' );
	$loader = new Rf_Site_Functionality_Snippet_Loader( $dir );
	$loader->load_snippets();
	mc_assert( function_exists( 'mc_phase3_live' ), 'wrong secret still loads the snippet' );
	mc_assert( ! is_file( $dir . '/snippets-disabled.php' ), 'wrong secret does not write the flag' );

	$store->maybe_disable( $key );
	mc_assert( is_file( $dir . '/snippets-disabled.php' ), 'correct secret writes the flag' );
	$loader2 = new Rf_Site_Functionality_Snippet_Loader( $dir );
	$loader2->load_snippets();
	mc_assert( ! function_exists( 'mc_phase3_blocked' ), 'flagged loader does not define a new snippet function' );
	file_put_contents( $dir . '/blocked.php', "<?php\nfunction mc_phase3_blocked() { return true; }\n" );
	$loader3 = new Rf_Site_Functionality_Snippet_Loader( $dir );
	$loader3->load_snippets();
	mc_assert( ! function_exists( 'mc_phase3_blocked' ), 'flag present skips snippets' );

	mc_assert( false === $store->clear_flag( array() ), 'user without manage_options cannot clear the flag' );
	mc_assert( is_file( $dir . '/snippets-disabled.php' ), 'failed clear leaves the flag' );
	mc_assert( true === $store->clear_flag( array( 'manage_options' => true ) ), 'manage_options can clear the flag' );
	mc_assert( ! is_file( $dir . '/snippets-disabled.php' ), 'flag file is gone after a permitted clear' );
	mc_assert( false === $store->set_disabled( array(), true ), 'user without manage_options cannot turn safe mode on' );
	mc_assert( true === $store->set_disabled( array( 'manage_options' => true ), true ), 'manage_options can turn safe mode on' );
	mc_assert( is_file( $dir . '/snippets-disabled.php' ), 'set_disabled writes the flag' );
	mc_assert( true === $store->set_disabled( array( 'manage_options' => true ), false ), 'manage_options can turn safe mode off' );
	mc_assert( ! is_file( $dir . '/snippets-disabled.php' ), 'set_disabled removes the flag' );

	$php_bin = defined( 'PHP_BINARY' ) ? PHP_BINARY : 'php';
	$spec    = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	foreach ( array( '1', '2' ) as $earlier ) {
		$rerun = escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $plugin_dir . '/tests/run.php' ) . ' ' . $earlier;
		$proc  = proc_open( $rerun, $spec, $pipes );
		$code  = 1;
		if ( is_resource( $proc ) ) {
			fclose( $pipes[0] );
			stream_get_contents( $pipes[1] );
			stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			$code = proc_close( $proc );
		}
		mc_assert( 0 === $code, 'phase ' . $earlier . ' still exits 0' );
	}

	mc_rrmdir( $dir );
	if ( $failed > 0 ) {
		fwrite( STDERR, "{$failed} assertion(s) failed\n" );
		exit( 1 );
	}
	fwrite( STDOUT, "phase 3 ok\n" );
}

/**
 * @return void
 */
function mc_run_phase4() {
	global $failed, $plugin_dir;

	$dir = sys_get_temp_dir() . '/rf-site-functionality-headers-' . getmypid();
	mc_rrmdir( $dir );
	mkdir( $dir, 0755, true );
	file_put_contents( $dir . '/plain.php', "<?php\nfunction mc_phase4_plain() { return true; }\n" );
	file_put_contents( $dir . '/late.php', "<?php\n/**\n * Priority: 20\n */\nfile_put_contents( " . var_export( $dir . '/order.log', true ) . ", \"20\\n\", FILE_APPEND );\n" );
	file_put_contents( $dir . '/early.php', "<?php\n/**\n * Priority: 5\n */\nfile_put_contents( " . var_export( $dir . '/order.log', true ) . ", \"5\\n\", FILE_APPEND );\n" );
	file_put_contents( $dir . '/adminish.php', "<?php\n/**\n * Run-Context: frontend-only\n */\nfunction mc_phase4_front() { return true; }\n" );
	file_put_contents( $dir . '/url.php', "<?php\n/**\n * URL-Contains: /hello\n */\nfunction mc_phase4_url() { return true; }\n" );

	$loader = new Rf_Site_Functionality_Snippet_Loader( $dir );
	$loader->load_snippets( array( 'is_admin' => false ) );
	mc_assert( function_exists( 'mc_phase4_plain' ), 'headerless php loads immediately' );
	mc_assert( function_exists( 'mc_phase4_front' ), 'frontend-only loads on the front' );
	$order = is_file( $dir . '/order.log' ) ? file_get_contents( $dir . '/order.log' ) : '';
	mc_assert( "5\n20\n" === $order, 'lower priority number runs first' );
	mc_assert( ! function_exists( 'mc_phase4_url' ), 'conditional snippet is not included in the early batch' );

	$loader->run_scheduled( array( 'url' => '/other', 'is_admin' => false ) );
	mc_assert( ! function_exists( 'mc_phase4_url' ), 'unmatched url condition does not load' );
	$loader->run_scheduled( array( 'url' => '/hello-world', 'is_admin' => false ) );
	mc_assert( function_exists( 'mc_phase4_url' ), 'matched url condition loads on the scheduled callback' );

	$admin_dir = $dir . '-admin';
	mkdir( $admin_dir, 0755, true );
	file_put_contents( $admin_dir . '/front.php', "<?php\n/**\n * Run-Context: frontend-only\n */\nfunction mc_phase4_not_in_admin() { return true; }\n" );
	$admin_loader = new Rf_Site_Functionality_Snippet_Loader( $admin_dir );
	$admin_loader->load_snippets( array( 'is_admin' => true ) );
	mc_assert( ! function_exists( 'mc_phase4_not_in_admin' ), 'frontend-only stays out of admin' );

	$round = "<?php\n/**\n * Description stays here\n * Run-Context: everywhere\n * Priority: 10\n */\n";
	$updated = Rf_Site_Functionality_Snippet_Meta::update( $round, 'admin-only', 5 );
	mc_assert( false !== strpos( $updated, 'Description stays here' ), 'description line survives a header update' );
	mc_assert( false !== strpos( $updated, 'Run-Context: admin-only' ), 'run context is updated' );
	mc_assert( false !== strpos( $updated, 'Priority: 5' ), 'priority is updated' );

	$php_bin = defined( 'PHP_BINARY' ) ? PHP_BINARY : 'php';
	$spec    = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	foreach ( array( '1', '2', '3' ) as $earlier ) {
		$rerun = escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $plugin_dir . '/tests/run.php' ) . ' ' . $earlier;
		$proc  = proc_open( $rerun, $spec, $pipes );
		$code  = 1;
		if ( is_resource( $proc ) ) {
			fclose( $pipes[0] );
			stream_get_contents( $pipes[1] );
			stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			$code = proc_close( $proc );
		}
		mc_assert( 0 === $code, 'phase ' . $earlier . ' still exits 0' );
	}

	mc_rrmdir( $dir );
	mc_rrmdir( $admin_dir );
	if ( $failed > 0 ) {
		fwrite( STDERR, "{$failed} assertion(s) failed\n" );
		exit( 1 );
	}
	fwrite( STDOUT, "phase 4 ok\n" );
}

/**
 * @return void
 */
function mc_run_phase5() {
	global $failed, $plugin_dir;

	$dir = sys_get_temp_dir() . '/rf-site-functionality-assets-' . getmypid();
	mc_rrmdir( $dir );
	mkdir( $dir, 0755, true );
	file_put_contents( $dir . '/look.css', "<?php echo \"ran\";\n" );
	file_put_contents( $dir . '/look.js', "console.log('ran');\n" );
	file_put_contents( $dir . '/block.php', "<?php\n/**\n * Type: content\n * Hook: shortcode\n */\necho 'from-content';\n" );
	file_put_contents( $dir . '/real.php', "<?php\nfunction mc_phase5_php() { return true; }\n" );

	$loader = new Rf_Site_Functionality_Snippet_Loader( $dir );
	ob_start();
	$loader->load_snippets( array( 'is_admin' => false ) );
	$noise = ob_get_clean();
	mc_assert( false === strpos( (string) $noise, 'ran' ), 'css file is not executed' );
	mc_assert( ! function_exists( 'mc_phase5_from_css' ), 'css file is not included' );
	$styles = implode( ' ', $loader->enqueued_styles );
	$scripts = implode( ' ', $loader->enqueued_scripts );
	mc_assert( false !== strpos( $styles, 'look.css' ), 'css file is enqueued' );
	mc_assert( false !== strpos( $scripts, 'look.js' ), 'js file is enqueued' );
	mc_assert( false === strpos( $styles, 'real.php' ), 'php snippet is not on the style queue' );
	mc_assert( 'from-content' === $loader->render_shortcode( array( 'id' => 'block' ) ), 'shortcode prints the content snippet' );
	mc_assert( '' === $loader->render_shortcode( array( 'id' => 'missing' ) ), 'unknown shortcode id prints nothing' );

	mc_rrmdir( $dir );
	mc_rerun_phases( array( '1', '2', '3', '4' ), $plugin_dir );
	if ( $failed > 0 ) {
		fwrite( STDERR, "{$failed} assertion(s) failed\n" );
		exit( 1 );
	}
	fwrite( STDOUT, "phase 5 ok\n" );
}

/**
 * @param string[] $phases Phase numbers.
 * @param string   $plugin_dir Plugin directory.
 * @return void
 */
function mc_rerun_phases( $phases, $plugin_dir ) {
	global $failed;
	$php_bin = defined( 'PHP_BINARY' ) ? PHP_BINARY : 'php';
	$spec    = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	foreach ( $phases as $earlier ) {
		$rerun = escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $plugin_dir . '/tests/run.php' ) . ' ' . $earlier;
		$proc  = proc_open( $rerun, $spec, $pipes );
		$code  = 1;
		if ( is_resource( $proc ) ) {
			fclose( $pipes[0] );
			stream_get_contents( $pipes[1] );
			stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			$code = proc_close( $proc );
		}
		mc_assert( 0 === $code, 'phase ' . $earlier . ' still exits 0' );
	}
}

/**
 * @return void
 */
function mc_run_phase6() {
	global $failed, $plugin_dir;

	$dir = sys_get_temp_dir() . '/rf-site-functionality-zip-' . getmypid();
	mc_rrmdir( $dir );
	mkdir( $dir, 0755, true );
	$php_body = "<?php\necho 'php-body';\n";
	$css_body = "body { color: #111; }\n";
	file_put_contents( $dir . '/round.php', $php_body );
	file_put_contents( $dir . '/round.css', $css_body );
	file_put_contents( $dir . '/safe-mode.key', 'secret-key' );
	$zip_path = $dir . '/out.zip';
	mc_assert( true === Rf_Site_Functionality_Snippet_Zip::export( $dir, $zip_path ), 'export writes a zip' );

	$zip = new ZipArchive();
	$zip->open( $zip_path );
	mc_assert( false === $zip->locateName( 'safe-mode.key' ), 'zip does not contain the safe-mode key' );
	$zip->close();

	$restore = $dir . '-restore';
	mkdir( $restore, 0755, true );
	mc_assert( true === Rf_Site_Functionality_Snippet_Zip::import( $zip_path, $restore, true ), 'import restores files' );
	mc_assert( file_get_contents( $restore . '/round.php' ) === $php_body, 'php file round-trips' );
	mc_assert( file_get_contents( $restore . '/round.css' ) === $css_body, 'css file round-trips' );

	file_put_contents( $restore . '/round.php', "<?php\necho 'edited';\n" );
	mc_assert( true === Rf_Site_Functionality_Snippet_Zip::import( $zip_path, $restore, false ), 'import without confirm returns' );
	mc_assert( false !== strpos( file_get_contents( $restore . '/round.php' ), 'edited' ), 'import without confirm leaves the existing file' );

	$sentinel_dir = sys_get_temp_dir() . '/rf-site-functionality-sentinel-' . getmypid();
	mkdir( $sentinel_dir, 0755, true );
	$sentinel = $sentinel_dir . '/wp-config.php';
	file_put_contents( $sentinel, 'original-config' );
	$slip = $dir . '/slip.zip';
	$slip_zip = new ZipArchive();
	$slip_zip->open( $slip, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	$slip_zip->addFromString( '../wp-config.php', 'pwned' );
	$slip_zip->close();
	mc_assert( 'path' === Rf_Site_Functionality_Snippet_Zip::import( $slip, $dir, true ), 'zip slip is rejected' );
	mc_assert( 'original-config' === file_get_contents( $sentinel ), 'wp-config.php is unchanged' );

	mc_rrmdir( $dir );
	mc_rrmdir( $restore );
	mc_rrmdir( $sentinel_dir );
	mc_rerun_phases( array( '1', '2', '3', '4', '5' ), $plugin_dir );
	if ( $failed > 0 ) {
		fwrite( STDERR, "{$failed} assertion(s) failed\n" );
		exit( 1 );
	}
	fwrite( STDOUT, "phase 6 ok\n" );
}

/**
 * @return void
 */
function mc_run_phase7() {
	global $failed, $plugin_dir;

	$storage = sys_get_temp_dir() . '/rf-site-functionality-mu-storage-' . getmypid();
	$mu      = sys_get_temp_dir() . '/rf-site-functionality-mu-' . getmypid();
	mc_rrmdir( $storage );
	mc_rrmdir( $mu );
	mkdir( $storage, 0755, true );
	mkdir( $mu, 0755, true );
	file_put_contents( $storage . '/mu-snippet.php', "<?php\nfunction mc_phase7_mu() { return true; }\n" );

	$mu_file = $mu . '/rf-site-functionality-loader.php';
	mc_assert( '' === Rf_Site_Functionality_Standalone::notice( $mu_file ), 'notice is empty when the mu file is absent' );
	mc_assert( ! is_file( $mu_file ), 'standalone off leaves the mu file absent' );
	mc_assert( true === Rf_Site_Functionality_Standalone::install( $mu, $plugin_dir, $storage ), 'standalone install writes the bootstrap' );
	mc_assert( '' !== Rf_Site_Functionality_Standalone::notice( $mu_file ), 'notice is set when the mu file exists' );
	$bootstrap = file_get_contents( $mu_file );
	mc_assert( false === strpos( $bootstrap, 'class-rf-site-functionality-admin.php' ), 'mu-plugin does not reference the admin class' );

	$child = $mu . '/child.php';
	file_put_contents(
		$child,
		"<?php\ndefine( 'ABSPATH', " . var_export( $mu, true ) . " );\nrequire " . var_export( $mu_file, true ) . ";\necho function_exists( 'mc_phase7_mu' ) ? 'yes' : 'no';\n"
	);
	$php  = defined( 'PHP_BINARY' ) ? PHP_BINARY : 'php';
	$spec = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$proc = proc_open( escapeshellarg( $php ) . ' ' . escapeshellarg( $child ), $spec, $pipes );
	$out  = '';
	if ( is_resource( $proc ) ) {
		fclose( $pipes[0] );
		$out = stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $proc );
	}
	mc_assert( false !== strpos( $out, 'yes' ), 'mu-plugin alone loads the snippet' );

	$uninstall = $plugin_dir . '/uninstall.php';
	$child_un  = $mu . '/uninstall-child.php';
	file_put_contents(
		$child_un,
		"<?php\ndefine( 'WP_UNINSTALL_PLUGIN', 'rf-site-functionality/rf-site-functionality.php' );\nrequire " . var_export( $uninstall, true ) . ";\necho rf_site_functionality_uninstall_keep_files( " . var_export( $storage, true ) . ", " . var_export( $mu_file, true ) . " ) ? 'kept' : 'lost';\necho is_dir( " . var_export( $storage, true ) . " ) ? 'dir' : 'nodir';\n"
	);
	$proc2 = proc_open( escapeshellarg( $php ) . ' ' . escapeshellarg( $child_un ), $spec, $pipes2 );
	$out2  = '';
	if ( is_resource( $proc2 ) ) {
		fclose( $pipes2[0] );
		$out2 = stream_get_contents( $pipes2[1] );
		stream_get_contents( $pipes2[2] );
		fclose( $pipes2[1] );
		fclose( $pipes2[2] );
		proc_close( $proc2 );
	}
	mc_assert( false !== strpos( $out2, 'kept' ) && false !== strpos( $out2, 'dir' ), 'uninstall leaves the storage directory' );

	mc_rrmdir( $storage );
	mc_rrmdir( $mu );
	mc_rerun_phases( array( '1', '2', '3', '4', '5', '6' ), $plugin_dir );
	if ( $failed > 0 ) {
		fwrite( STDERR, "{$failed} assertion(s) failed\n" );
		exit( 1 );
	}
	fwrite( STDOUT, "phase 7 ok\n" );
}

/**
 * @return void
 */
function mc_run_phase8() {
	global $failed;

	if ( ! class_exists( 'WP_Error' ) ) {
		/**
		 * Minimal error stub for store tests outside WordPress.
		 */
		class WP_Error {
			/**
			 * @var string
			 */
			private $code;

			/**
			 * @var string
			 */
			private $message;

			/**
			 * @param string $code    Error code.
			 * @param string $message Error message.
			 * @param mixed  $data    Unused data.
			 */
			public function __construct( $code = '', $message = '', $data = '' ) {
				$this->code    = $code;
				$this->message = $message;
				unset( $data );
			}

			/**
			 * @return string
			 */
			public function get_error_code() {
				return $this->code;
			}
		}
	}
	if ( ! function_exists( 'is_wp_error' ) ) {
		/**
		 * @param mixed $thing Value to test.
		 * @return bool
		 */
		function is_wp_error( $thing ) {
			return $thing instanceof WP_Error;
		}
	}

	$dir = sys_get_temp_dir() . '/rf-site-functionality-phase8-' . getmypid();
	mc_rrmdir( $dir );
	mkdir( $dir, 0755, true );
	$other = "<?php\necho 'keep';\n";
	file_put_contents( $dir . '/other.php', $other );
	$sentinel = sys_get_temp_dir() . '/rf-site-functionality-phase8-sentinel-' . getmypid() . '.php';
	file_put_contents( $sentinel, 'original-config' );

	$store  = new Rf_Site_Functionality_Snippet_Store( $dir );
	$source = "<?php\n/**\n * Round\n * Run-Context: admin-only\n */\necho 'one';\n";
	$bad    = $store->create( '../wp-config.php', $source );
	mc_assert( is_wp_error( $bad ), 'traversal filename is refused' );
	mc_assert( 'original-config' === file_get_contents( $sentinel ), 'sentinel file is unchanged' );
	mc_assert( $other === file_get_contents( $dir . '/other.php' ), 'other snippet is unchanged after a refused create' );

	$created = $store->create( 'round.php', $source );
	mc_assert( is_array( $created ) && 'disabled' === $created['status'], 'create returns disabled' );
	mc_assert( is_file( $dir . '/round.disabled.php' ), 'create writes .php.disabled' );
	mc_assert( ! is_file( $dir . '/round.php' ), 'create does not enable the file' );
	mc_assert( false !== strpos( file_get_contents( $dir . '/round.disabled.php' ), "defined( 'ABSPATH' )" ), 'create adds the direct-access guard' );

	$eval = $store->create( 'evil.php', "<?php\neval('echo 1;');\n" );
	mc_assert( is_wp_error( $eval ), 'eval source is refused' );
	mc_assert( ! is_file( $dir . '/evil.php' ) && ! is_file( $dir . '/evil.disabled.php' ), 'refused eval writes nothing' );

	$huge = $store->create( 'huge.php', str_repeat( 'a', Rf_Site_Functionality_Snippet_Store::MAX_SOURCE_BYTES + 1 ) );
	mc_assert( is_wp_error( $huge ), 'oversized source is refused' );
	mc_assert( ! is_file( $dir . '/huge.disabled.php' ), 'refused oversized write leaves no file' );

	$updated = $store->update( 'round.php', "<?php\n/**\n * Round\n * Run-Context: frontend-only\n */\necho 'two';\n" );
	mc_assert( is_array( $updated ) && 'disabled' === $updated['status'], 'update rewrites a disabled snippet' );
	mc_assert( false !== strpos( file_get_contents( $dir . '/round.disabled.php' ), 'two' ), 'updated source is on disk' );

	mc_assert( true === $store->enable( 'round.php' ), 'enable renames the file on' );
	mc_assert( is_file( $dir . '/round.php' ), 'enabled file is round.php' );
	$blocked = $store->update( 'round.php', "<?php\necho 'three';\n" );
	mc_assert( is_wp_error( $blocked ), 'update refuses an enabled snippet' );
	mc_assert( false === strpos( file_get_contents( $dir . '/round.php' ), 'three' ), 'refused update leaves the enabled source' );

	mc_assert( true === $store->disable( 'round.php' ), 'disable renames the file off' );
	file_put_contents( $dir . '/round.error.php', 'boom on line 1' );
	$deleted = $store->delete( 'round.php' );
	mc_assert( is_array( $deleted ) && 'deleted' === $deleted['status'], 'delete returns deleted' );
	mc_assert( ! is_file( $dir . '/round.php' ) && ! is_file( $dir . '/round.disabled.php' ) && ! is_file( $dir . '/round.error.php' ), 'delete removes the snippet and the error note' );
	mc_assert( $other === file_get_contents( $dir . '/other.php' ), 'other snippet is unchanged after the round trip' );

	$read = $store->read( 'other.php' );
	mc_assert( is_array( $read ) && 'other.php' === $read['filename'] && 'enabled' === $read['status'], 'read returns the other snippet' );
	mc_assert( ! isset( $read['path'] ), 'read does not return a path' );

	mc_rrmdir( $dir );
	if ( is_file( $sentinel ) ) {
		unlink( $sentinel );
	}
	if ( $failed > 0 ) {
		fwrite( STDERR, "{$failed} assertion(s) failed\n" );
		exit( 1 );
	}
	fwrite( STDOUT, "phase 8 ok\n" );
}

/**
 * Phase 9: automatic storage fallback, case preservation, and web-root lockdown.
 *
 * @return void
 */
function mc_run_phase9() {
	global $failed, $plugin_dir;

	require_once $plugin_dir . '/includes/storage-resolver.php';

	$base = sys_get_temp_dir() . '/rf-site-functionality-phase9-' . getmypid();
	mc_rrmdir( $base );
	$site_parent = $base . '/UpperCaseHost';
	$abspath     = $site_parent . '/public_html';
	$wp_content  = $abspath . '/wp-content';
	$temp_root   = $base . '/tmp';
	mkdir( $wp_content, 0755, true );
	mkdir( $temp_root, 0755, true );

	// 1. Sibling path preserves case of parent directory.
	$sibling_path = rf_site_functionality_sibling_snippets_dir( $abspath );
	mc_assert( false !== strpos( $sibling_path, 'UpperCaseHost' ), 'sibling path preserves filesystem case' );

	// 2. Writable parent chooses outside_root.
	$outside = rf_site_functionality_resolve_storage(
		array(
			'abspath'        => $abspath,
			'wp_content_dir' => $wp_content,
			'open_basedir'   => '',
			'temp_dir'       => $temp_root,
		)
	);
	mc_assert( 'outside_root' === $outside['tier'], 'writable parent selects outside_root' );
	mc_assert( false === $outside['inside_web_root'], 'outside_root is not inside web root' );
	mc_assert( true === $outside['writable'], 'outside_root is writable' );
	mc_assert( is_dir( $outside['dir'] ), 'outside_root directory was created' );

	// 3. open_basedir restricting to abspath falls back to wp-content/rf-snippets/<32-hex>/ and adopts temp + flat files.
	$legacy_temp = rf_site_functionality_temp_snippets_dir( $abspath, $temp_root );
	mkdir( $legacy_temp, 0755, true );
	file_put_contents( $legacy_temp . '/from-temp.php', "<?php\n// migrated\n" );
	$flat_base = $wp_content . '/rf-snippets';
	mkdir( $flat_base, 0755, true );
	file_put_contents( $flat_base . '/from-flat.mcphp', "<?php\necho 'flat';\n" );
	$fallback_ob = rf_site_functionality_resolve_storage(
		array(
			'abspath'        => $abspath,
			'wp_content_dir' => $wp_content,
			'open_basedir'   => $abspath . PATH_SEPARATOR . $temp_root,
			'temp_dir'       => $temp_root,
		)
	);
	mc_assert( 'wp_content' === $fallback_ob['tier'], 'open_basedir restriction falls back to wp_content' );
	mc_assert( 'open_basedir' === $fallback_ob['fallback_reason'], 'fallback reason records open_basedir' );
	mc_assert( true === $fallback_ob['inside_web_root'], 'wp_content fallback is marked inside web root' );
	mc_assert( 1 === preg_match( '/^[a-f0-9]{32}$/', basename( $fallback_ob['dir'] ) ), 'wp_content fallback uses a 32-hex random subfolder' );
	mc_assert( 'rf-snippets' === basename( dirname( $fallback_ob['dir'] ) ), 'random subfolder sits inside wp-content/rf-snippets' );
	mc_assert( is_file( dirname( $fallback_ob['dir'] ) . '/index.php' ) && is_file( dirname( $fallback_ob['dir'] ) . '/.htaccess' ) && is_file( dirname( $fallback_ob['dir'] ) . '/web.config' ), 'parent rf-snippets folder has lockdown files' );
	mc_assert( is_file( $fallback_ob['dir'] . '/from-temp.php' ), 'legacy temp snippet is adopted into random subfolder' );
	mc_assert( is_file( $fallback_ob['dir'] . '/from-flat.mcphp' ), 'flat 2.1.0 file is migrated into random subfolder' );
	mc_assert( ! is_dir( $legacy_temp ), 'legacy temp folder is removed after adoption' );

	// Repeated resolution reuses the exact same 32-hex subfolder.
	$fallback_again = rf_site_functionality_resolve_storage(
		array(
			'abspath'        => $abspath,
			'wp_content_dir' => $wp_content,
			'open_basedir'   => $abspath . PATH_SEPARATOR . $temp_root,
			'temp_dir'       => $temp_root,
		)
	);
	mc_assert( $fallback_ob['dir'] === $fallback_again['dir'], 'repeated resolution reuses the existing random subfolder' );

	// 4. Non-existent/unwritable parent of ABSPATH falls back to wp-content/rf-snippets/<32-hex> cleanly.
	$missing_parent_abs = $base . '/nonexistent-parent/public_html';
	$fallback_nw        = rf_site_functionality_resolve_storage(
		array(
			'abspath'        => $missing_parent_abs,
			'wp_content_dir' => $wp_content,
			'open_basedir'   => '',
			'temp_dir'       => $temp_root,
		)
	);
	mc_assert( 'wp_content' === $fallback_nw['tier'], 'unwritable parent falls back to wp_content' );
	mc_assert( 'parent_not_writable' === $fallback_nw['fallback_reason'], 'fallback reason records parent_not_writable' );

	// 5. Explicit custom_dir override wins.
	$custom_dir = $base . '/custom-snippets';
	mkdir( $custom_dir, 0755, true );
	$custom = rf_site_functionality_resolve_storage(
		array(
			'abspath'        => $abspath,
			'wp_content_dir' => $wp_content,
			'custom_dir'     => $custom_dir,
		)
	);
	mc_assert( 'custom' === $custom['tier'], 'custom_dir wins as custom tier' );
	mc_assert( $custom_dir === $custom['dir'], 'custom_dir path is returned unchanged' );

	// 6. Lockdown files, legacy .mcphp migration, and PHP-guarded files.
	$store = new Rf_Site_Functionality_Snippet_Store( $fallback_ob['dir'] );
	mc_assert( true === $store->ensure_dir(), 'ensure_dir succeeds on wp-content/rf-snippets subfolder' );
	file_put_contents( $fallback_ob['dir'] . '/old-off.mcphp.disabled', "<?php\necho 'secret';\n" );
	file_put_contents( $fallback_ob['dir'] . '/old-err.mcphp.error', 'Fatal boom on line 7' );
	file_put_contents( $fallback_ob['dir'] . '/snippets-disabled', '1' );
	$migrated = $store->migrate_legacy_files();
	mc_assert( $migrated >= 4, 'migrate_legacy_files converts legacy .mcphp, .disabled, .error, and flag files' );
	mc_assert( is_file( $fallback_ob['dir'] . '/from-flat.php' ) && ! is_file( $fallback_ob['dir'] . '/from-flat.mcphp' ), 'legacy .mcphp migrates to guarded .php' );
	mc_assert( is_file( $fallback_ob['dir'] . '/old-off.disabled.php' ) && ! is_file( $fallback_ob['dir'] . '/old-off.mcphp.disabled' ), 'legacy .mcphp.disabled migrates to .disabled.php' );
	mc_assert( is_file( $fallback_ob['dir'] . '/old-err.error.php' ) && ! is_file( $fallback_ob['dir'] . '/old-err.mcphp.error' ), 'legacy .mcphp.error migrates to .error.php' );
	mc_assert( is_file( $fallback_ob['dir'] . '/snippets-disabled.php' ) && ! is_file( $fallback_ob['dir'] . '/snippets-disabled' ), 'legacy snippets-disabled migrates to snippets-disabled.php' );

	$htaccess = (string) file_get_contents( $fallback_ob['dir'] . '/.htaccess' );
	mc_assert( false !== strpos( $htaccess, 'Require all denied' ), '.htaccess includes Apache 2.4 deny' );
	mc_assert( false !== strpos( $htaccess, 'Deny from all' ), '.htaccess includes Apache 2.2 deny' );
	mc_assert( false !== strpos( $htaccess, 'Options -Indexes' ), '.htaccess disables directory indexes' );
	$web_config = (string) file_get_contents( $fallback_ob['dir'] . '/web.config' );
	mc_assert( false !== strpos( $web_config, '<deny users="*" />' ), 'web.config denies all users on IIS' );
	mc_assert( is_file( $fallback_ob['dir'] . '/index.php' ), 'index.php is created' );

	// Legacy safe-mode.key migrates to PHP-guarded safe-mode-key.php and is deleted.
	file_put_contents( $fallback_ob['dir'] . '/safe-mode.key', '0123456789abcdef0123456789abcdef' );
	$key = $store->ensure_key();
	mc_assert( '0123456789abcdef0123456789abcdef' === $key, 'ensure_key preserves legacy key value during migration' );
	mc_assert( is_file( $fallback_ob['dir'] . '/safe-mode-key.php' ), 'safe-mode-key.php is written' );
	mc_assert( ! is_file( $fallback_ob['dir'] . '/safe-mode.key' ), 'legacy plain-text safe-mode.key is removed' );
	mc_assert( true === $store->maybe_disable( $key ), 'maybe_disable accepts migrated key' );

	// Direct PHP execution of EVERY stored file outputs nothing (Nginx/PHP-FPM safe).
	$php  = defined( 'PHP_BINARY' ) ? PHP_BINARY : 'php';
	$spec = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	foreach ( array( 'from-flat.php', 'old-off.disabled.php', 'old-err.error.php', 'safe-mode-key.php', 'snippets-disabled.php' ) as $guarded_name ) {
		$proc = proc_open( escapeshellarg( $php ) . ' ' . escapeshellarg( $fallback_ob['dir'] . '/' . $guarded_name ), $spec, $pipes );
		$out  = '';
		if ( is_resource( $proc ) ) {
			fclose( $pipes[0] );
			$out = (string) stream_get_contents( $pipes[1] );
			stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			proc_close( $proc );
		}
		mc_assert( '' === trim( $out ), 'direct PHP execution of ' . $guarded_name . ' outputs nothing' );
	}

	// Internal files are excluded from snippet listing and zip export.
	mc_assert( ! $store->is_safe_filename( 'safe-mode-key.php' ), 'safe-mode-key.php is not a snippet filename' );
	mc_assert( ! $store->is_safe_filename( 'snippets-disabled.php' ), 'snippets-disabled.php is not a snippet filename' );
	$zip_path = $base . '/export.zip';
	mc_assert( true === Rf_Site_Functionality_Snippet_Zip::export( $fallback_ob['dir'], $zip_path ), 'zip export succeeds' );
	$zip = new ZipArchive();
	$zip->open( $zip_path );
	mc_assert( false === $zip->locateName( 'safe-mode-key.php' ), 'zip excludes safe-mode-key.php' );
	mc_assert( false === $zip->locateName( 'snippets-disabled.php' ), 'zip excludes snippets-disabled.php' );
	mc_assert( false === $zip->locateName( 'web.config' ), 'zip excludes web.config' );
	$zip->close();

	mc_rrmdir( $base );
	if ( $failed > 0 ) {
		fwrite( STDERR, "{$failed} assertion(s) failed\n" );
		exit( 1 );
	}
	fwrite( STDOUT, "phase 9 ok\n" );
}

/**
 * Phase 10: host private_html outside-web-root detection and safe fallback adoption.
 *
 * @return void
 */
function mc_run_phase10() {
	global $failed, $plugin_dir;

	require_once $plugin_dir . '/includes/storage-resolver.php';

	$base = sys_get_temp_dir() . '/rf-site-functionality-phase10-' . getmypid();
	mc_rrmdir( $base );

	// 1. Existing writable private_html is chosen when sibling cannot be used, and adopts both 2.1.0 flat and 2.2.0 32-hex fallback files.
	$cw_parent  = $base . '/CloudwaysApp';
	$cw_abs     = $cw_parent . '/public_html';
	$cw_priv    = $cw_parent . '/private_html';
	$cw_content = $cw_abs . '/wp-content';
	$cw_tmp     = $base . '/tmp';
	mkdir( $cw_content, 0755, true );
	mkdir( $cw_priv, 0775, true );
	mkdir( $cw_tmp, 0755, true );

	$fb_base = $cw_content . '/rf-snippets';
	$fb_sub  = $fb_base . '/0123456789abcdef0123456789abcdef';
	mkdir( $fb_sub, 0755, true );
	file_put_contents( $fb_base . '/index.php', "<?php\n// silence\n" );
	file_put_contents( $fb_base . '/.htaccess', "Require all denied\n" );
	file_put_contents( $fb_base . '/web.config', "<configuration />\n" );
	file_put_contents( $fb_base . '/rf-lockdown-probe.php', "<?php\nexit;\n" );
	file_put_contents( $fb_base . '/legacy-flat.php', "<?php\n// flat snippet\n" );
	file_put_contents( $fb_sub . '/index.php', "<?php\n// silence\n" );
	file_put_contents( $fb_sub . '/.htaccess', "Require all denied\n" );
	file_put_contents( $fb_sub . '/from-sub.php', "<?php\n// sub snippet\n" );
	file_put_contents( $fb_sub . '/off-sub.disabled.php', "<?php\n// disabled snippet\n" );
	file_put_contents( $fb_sub . '/safe-mode-key.php', "<?php\nexit;\n// key123\n" );

	$resolved = rf_site_functionality_resolve_storage(
		array(
			'abspath'        => $cw_abs,
			'wp_content_dir' => $cw_content,
			'open_basedir'   => $cw_abs . PATH_SEPARATOR . $cw_priv . PATH_SEPARATOR . $cw_tmp,
			'temp_dir'       => $cw_tmp,
		)
	);
	$expected_priv = rf_site_functionality_private_html_snippets_dir( $cw_abs );
	mc_assert( 'outside_root' === $resolved['tier'], 'private_html resolves as outside_root' );
	mc_assert( false === $resolved['inside_web_root'], 'private_html is marked outside web root' );
	mc_assert( true === $resolved['writable'], 'private_html is marked writable' );
	mc_assert( '' === $resolved['fallback_reason'], 'private_html has empty fallback_reason' );
	mc_assert( realpath( $expected_priv ) === realpath( $resolved['dir'] ), 'resolved dir matches private_html/mc-snippets-<hash>' );
	mc_assert( "<?php\n// flat snippet\n" === file_get_contents( $resolved['dir'] . '/legacy-flat.php' ), 'flat 2.1.0 snippet adopted into private_html' );
	mc_assert( "<?php\n// sub snippet\n" === file_get_contents( $resolved['dir'] . '/from-sub.php' ), '32-hex 2.2.0 snippet adopted into private_html' );
	mc_assert( "<?php\n// disabled snippet\n" === file_get_contents( $resolved['dir'] . '/off-sub.disabled.php' ), 'disabled snippet adopted into private_html' );
	mc_assert( "<?php\nexit;\n// key123\n" === file_get_contents( $resolved['dir'] . '/safe-mode-key.php' ), 'safe-mode key adopted into private_html' );
	mc_assert( ! is_file( $resolved['dir'] . '/.htaccess' ) && ! is_file( $resolved['dir'] . '/web.config' ) && ! is_file( $resolved['dir'] . '/rf-lockdown-probe.php' ), 'web-root lockdown files are not copied into private_html' );
	mc_assert( ! is_dir( $fb_base ), 'empty wp-content/rf-snippets fallback folder is cleaned up after adoption' );

	// 2. Missing private_html is NOT created and falls back to wp-content/rf-snippets/<32-hex>/.
	$no_priv_parent  = $base . '/NoPrivateHtml';
	$no_priv_abs     = $no_priv_parent . '/public_html';
	$no_priv_content = $no_priv_abs . '/wp-content';
	$no_priv_dir     = $no_priv_parent . '/private_html';
	mkdir( $no_priv_content, 0755, true );
	$no_priv = rf_site_functionality_resolve_storage(
		array(
			'abspath'        => $no_priv_abs,
			'wp_content_dir' => $no_priv_content,
			'open_basedir'   => $no_priv_abs . PATH_SEPARATOR . $no_priv_dir,
			'temp_dir'       => $cw_tmp,
		)
	);
	mc_assert( 'wp_content' === $no_priv['tier'], 'missing private_html falls back to wp_content' );
	mc_assert( ! is_dir( $no_priv_dir ), 'missing private_html directory is never created' );

	// 3. open_basedir blocking private_html falls back cleanly to wp_content.
	$blocked_parent  = $base . '/BlockedPrivateHtml';
	$blocked_abs     = $blocked_parent . '/public_html';
	$blocked_priv    = $blocked_parent . '/private_html';
	$blocked_content = $blocked_abs . '/wp-content';
	mkdir( $blocked_content, 0755, true );
	mkdir( $blocked_priv, 0775, true );
	$blocked = rf_site_functionality_resolve_storage(
		array(
			'abspath'        => $blocked_abs,
			'wp_content_dir' => $blocked_content,
			'open_basedir'   => $blocked_abs,
			'temp_dir'       => $cw_tmp,
		)
	);
	mc_assert( 'wp_content' === $blocked['tier'], 'open_basedir blocking private_html falls back to wp_content' );
	mc_assert( 'open_basedir' === $blocked['fallback_reason'], 'blocked private_html reports open_basedir' );
	mc_assert( ! is_dir( rf_site_functionality_private_html_snippets_dir( $blocked_abs ) ), 'blocked private_html subdir is not created' );

	// 4. Explicit custom_dir still overrides private_html.
	$custom_dir = $base . '/custom-wins';
	mkdir( $custom_dir, 0755, true );
	$custom = rf_site_functionality_resolve_storage(
		array(
			'abspath'        => $cw_abs,
			'wp_content_dir' => $cw_content,
			'open_basedir'   => $cw_abs . PATH_SEPARATOR . $cw_priv . PATH_SEPARATOR . $custom_dir,
			'custom_dir'     => $custom_dir,
		)
	);
	mc_assert( 'custom' === $custom['tier'] && $custom_dir === $custom['dir'], 'custom_dir takes precedence over private_html' );

	// 5. Adoption conflict keeps populated wp-content/rf-snippets active instead of stranding or overwriting snippets.
	$conf_parent  = $base . '/ConflictApp';
	$conf_abs     = $conf_parent . '/public_html';
	$conf_priv    = $conf_parent . '/private_html';
	$conf_content = $conf_abs . '/wp-content';
	mkdir( $conf_content . '/rf-snippets/fedcba9876543210fedcba9876543210', 0755, true );
	mkdir( rf_site_functionality_private_html_snippets_dir( $conf_abs ), 0775, true );
	file_put_contents( $conf_content . '/rf-snippets/fedcba9876543210fedcba9876543210/dup.php', "<?php\n// old\n" );
	file_put_contents( rf_site_functionality_private_html_snippets_dir( $conf_abs ) . '/dup.php', "<?php\n// newer-longer-content\n" );
	$conf_res = rf_site_functionality_resolve_storage(
		array(
			'abspath'        => $conf_abs,
			'wp_content_dir' => $conf_content,
			'open_basedir'   => $conf_abs . PATH_SEPARATOR . $conf_priv,
			'temp_dir'       => $cw_tmp,
		)
	);
	mc_assert( 'wp_content' === $conf_res['tier'], 'adoption conflict falls back to populated wp_content instead of stranding snippets' );
	mc_assert( "<?php\n// old\n" === file_get_contents( $conf_content . '/rf-snippets/fedcba9876543210fedcba9876543210/dup.php' ), 'conflicting source snippet is preserved intact' );
	mc_assert( "<?php\n// newer-longer-content\n" === file_get_contents( rf_site_functionality_private_html_snippets_dir( $conf_abs ) . '/dup.php' ), 'conflicting destination snippet is not overwritten' );

	// 6. Snippet_Store::sync_file_perms() preserves group-write (0664) inside 0775 dirs and leaves 0755 dirs untouched on POSIX.
	$perm_file = $resolved['dir'] . '/perm-check.php';
	file_put_contents( $perm_file, "<?php\n// perm check\n" );
	Rf_Site_Functionality_Snippet_Store::sync_file_perms( $perm_file );
	mc_assert( is_file( $perm_file ), 'sync_file_perms preserves written file on all platforms' );
	if ( '/' === DIRECTORY_SEPARATOR ) {
		@chmod( $resolved['dir'], 0775 );
		@chmod( $perm_file, 0644 );
		Rf_Site_Functionality_Snippet_Store::sync_file_perms( $perm_file );
		clearstatcache( true, $perm_file );
		$synced_mode = fileperms( $perm_file ) & 0777;
		mc_assert( 0 !== ( $synced_mode & 0020 ) && 0 === ( $synced_mode & 0002 ), 'sync_file_perms sets group-write without world-write inside 0775 dir' );

		$strict_dir  = $base . '/StrictDir';
		$strict_file = $strict_dir . '/strict.php';
		mkdir( $strict_dir, 0755, true );
		@chmod( $strict_dir, 0755 );
		file_put_contents( $strict_file, "<?php\n// strict\n" );
		@chmod( $strict_file, 0644 );
		Rf_Site_Functionality_Snippet_Store::sync_file_perms( $strict_file );
		clearstatcache( true, $strict_file );
		$strict_mode = fileperms( $strict_file ) & 0777;
		mc_assert( 0 === ( $strict_mode & 0020 ), 'sync_file_perms leaves 0644 untouched inside 0755 dir' );
	}

	// 7. Main plugin header declares Git Updater metadata matching release workflow.
	$plugin_header = (string) file_get_contents( $plugin_dir . '/rf-site-functionality.php' );
	mc_assert( false !== strpos( $plugin_header, 'GitHub Plugin URI: https://github.com/Roots-and-Fruit/rf-site-functionality' ), 'plugin header includes GitHub Plugin URI' );
	mc_assert( false !== strpos( $plugin_header, 'Primary Branch:    main' ), 'plugin header includes Primary Branch: main' );
	mc_assert( false !== strpos( $plugin_header, 'Release Asset:     true' ), 'plugin header includes Release Asset: true' );

	mc_rrmdir( $base );
	if ( $failed > 0 ) {
		fwrite( STDERR, "{$failed} assertion(s) failed\n" );
		exit( 1 );
	}
	fwrite( STDOUT, "phase 10 ok\n" );
}
if ( '1' === $phase ) {
	mc_run_phase1();
} elseif ( '2' === $phase ) {
	mc_run_phase2();
} elseif ( '3' === $phase ) {
	mc_run_phase3();
} elseif ( '4' === $phase ) {
	mc_run_phase4();
} elseif ( '5' === $phase ) {
	mc_run_phase5();
} elseif ( '6' === $phase ) {
	mc_run_phase6();
} elseif ( '7' === $phase ) {
	mc_run_phase7();
} elseif ( '8' === $phase ) {
	mc_run_phase8();
} elseif ( '9' === $phase ) {
	mc_run_phase9();
} elseif ( '10' === $phase ) {
	mc_run_phase10();
} else {
	fwrite( STDERR, "Unknown phase: {$phase}\n" );
	exit( 1 );
}

