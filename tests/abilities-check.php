<?php
/**
 * Ability round-trip against a throwaway directory.
 *
 * Run with:
 * studio wp eval-file wp-content/plugins/rf-site-functionality/tests/abilities-check.php
 *
 * @package Rf_Site_Functionality
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "Load this file with studio wp eval-file.\n" );
	exit( 1 );
}

$GLOBALS['mc_ability_failed'] = 0;

/**
 * @param bool   $condition Condition.
 * @param string $message   Failure message.
 * @return void
 */
function mc_ability_assert( $condition, $message ) {
	if ( $condition ) {
		fwrite( STDOUT, "PASS {$message}\n" );
		return;
	}
	$GLOBALS['mc_ability_failed']++;
	fwrite( STDERR, "FAIL {$message}\n" );
}

/**
 * @param string $dir Directory.
 * @return void
 */
function mc_ability_rrmdir( $dir ) {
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
			mc_ability_rrmdir( $path );
		} else {
			unlink( $path );
		}
	}
	rmdir( $dir );
}

$names = array(
	'rf-site-functionality/list-snippets',
	'rf-site-functionality/get-snippet',
	'rf-site-functionality/enable-snippet',
	'rf-site-functionality/disable-snippet',
	'rf-site-functionality/create-snippet',
	'rf-site-functionality/update-snippet',
	'rf-site-functionality/delete-snippet',
	'rf-site-functionality/inspect-migration-source',
	'rf-site-functionality/migrate-snippets',
);

global $wpdb;
$dir       = sys_get_temp_dir() . '/rf-site-functionality-abilities-' . getmypid();
$sentinel  = sys_get_temp_dir() . '/rf-site-functionality-abilities-sentinel-' . getmypid() . '.php';
$role      = 'mc_fn_ability_tester';
$user_id   = 0;
$tmp_table = $wpdb->prefix . 'rf_test_snippets_' . getmypid();

mc_ability_rrmdir( $dir );
mkdir( $dir, 0755, true );
file_put_contents( $sentinel, 'original-config' );
$other = "<?php\necho 'keep';\n";
file_put_contents( $dir . '/other.php', $other );

try {
	mc_ability_assert( function_exists( 'wp_get_ability' ), 'abilities API is available' );
	foreach ( $names as $name ) {
		$ability = wp_get_ability( $name );
		mc_ability_assert( $ability instanceof WP_Ability, $name . ' is registered' );
		if ( $ability instanceof WP_Ability ) {
			$meta = $ability->get_meta();
			mc_ability_assert( isset( $meta['show_in_rest'] ) && false === $meta['show_in_rest'], $name . ' stays off the REST API' );
			mc_ability_assert( ! empty( $meta['mcp']['public'] ), $name . ' is visible to MCP' );
		}
	}

	remove_role( $role );
	add_role( $role, 'MC Ability Tester', array( 'read' => true ) );
	$user_id = wp_insert_user(
		array(
			'user_login' => 'mc_fn_ability_' . wp_generate_password( 6, false ),
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => 'mc-fn-ability-' . wp_rand( 1000, 9999 ) . '@example.com',
			'role'       => $role,
		)
	);
	mc_ability_assert( ! is_wp_error( $user_id ), 'tester user exists' );
	if ( is_wp_error( $user_id ) ) {
		throw new RuntimeException( 'user' );
	}

	$store = new Rf_Site_Functionality_Snippet_Store( $dir );
	add_filter(
		'rf_site_functionality_snippet_store',
		static function () use ( $store ) {
			return $store;
		}
	);

	wp_set_current_user( $user_id );
	$refused = wp_get_ability( 'rf-site-functionality/create-snippet' )->execute(
		array(
			'filename' => 'round.php',
			'content'  => "<?php\necho 'round';\n",
		)
	);
	mc_ability_assert( is_wp_error( $refused ), 'user without the caps cannot create' );
	mc_ability_assert( ! is_file( $dir . '/round.php' ) && ! is_file( $dir . '/round.disabled.php' ), 'refused create writes nothing' );

	$refused_inspect = wp_get_ability( 'rf-site-functionality/inspect-migration-source' )->execute( array() );
	mc_ability_assert( is_wp_error( $refused_inspect ), 'user without read cap cannot inspect migration source' );
	$refused_migrate = wp_get_ability( 'rf-site-functionality/migrate-snippets' )->execute( array() );
	mc_ability_assert( is_wp_error( $refused_migrate ), 'user without edit cap cannot migrate snippets' );

	$user = new WP_User( $user_id );
	$user->add_cap( 'read_mc_snippets' );
	$user->add_cap( 'edit_mc_snippets' );
	$user->add_cap( 'delete_mc_snippets' );
	clean_user_cache( $user_id );
	wp_set_current_user( 0 );
	wp_set_current_user( $user_id );

	$traversal = wp_get_ability( 'rf-site-functionality/create-snippet' )->execute(
		array(
			'filename' => '../wp-config.php',
			'content'  => "<?php\necho 'no';\n",
		)
	);
	mc_ability_assert( is_wp_error( $traversal ) && 'rf_site_functionality_invalid_filename' === $traversal->get_error_code(), 'traversal filename is refused' );
	mc_ability_assert( 'original-config' === file_get_contents( $sentinel ), 'sentinel file is unchanged' );

	$seen = array();
	add_action(
		'rf_site_functionality_snippet_changed',
		static function ( $change ) use ( &$seen ) {
			$seen[] = $change;
		}
	);

	$created = wp_get_ability( 'rf-site-functionality/create-snippet' )->execute(
		array(
			'filename' => 'round.php',
			'content'  => "<?php\n/**\n * Round\n * Run-Context: admin-only\n */\necho 'one';\n",
		)
	);
	if ( is_wp_error( $created ) ) {
		fwrite( STDERR, 'create error: ' . $created->get_error_code() . ' ' . $created->get_error_message() . "\n" );
	}
	mc_ability_assert( is_array( $created ) && 'disabled' === $created['status'], 'create returns disabled' );
	mc_ability_assert( is_file( $dir . '/round.disabled.php' ) && ! is_file( $dir . '/round.php' ), 'create lands on .php.disabled' );

	$listed = wp_get_ability( 'rf-site-functionality/list-snippets' )->execute( array( 'status' => 'disabled' ) );
	if ( is_wp_error( $listed ) ) {
		fwrite( STDERR, 'list error: ' . $listed->get_error_code() . ' ' . $listed->get_error_message() . "\n" );
	}
	mc_ability_assert( is_array( $listed ), 'list returns rows' );
	$found = false;
	if ( is_array( $listed ) ) {
		foreach ( $listed as $row ) {
			if ( isset( $row['filename'] ) && 'round.php' === $row['filename'] ) {
				$found = 'disabled' === $row['status'] && 'admin-only' === $row['run_context'] && ! isset( $row['path'] );
			}
		}
	}
	mc_ability_assert( $found, 'list includes the disabled snippet without a path' );

	$got = wp_get_ability( 'rf-site-functionality/get-snippet' )->execute( array( 'filename' => 'round.php' ) );
	mc_ability_assert( is_array( $got ) && isset( $got['content'] ) && false !== strpos( $got['content'], 'one' ), 'get returns the source' );
	mc_ability_assert( is_array( $got ) && ! isset( $got['path'] ), 'get does not return a path' );
	mc_ability_assert( $other === file_get_contents( $dir . '/other.php' ), 'list and get leave the other snippet alone' );

	$updated = wp_get_ability( 'rf-site-functionality/update-snippet' )->execute(
		array(
			'filename' => 'round.php',
			'content'  => "<?php\necho 'two';\n",
		)
	);
	mc_ability_assert( is_array( $updated ) && 'disabled' === $updated['status'], 'update rewrites the disabled snippet' );

	file_put_contents( $dir . '/evil.disabled.php', "<?php\neval('echo 1;');\n" );
	$evil = wp_get_ability( 'rf-site-functionality/enable-snippet' )->execute( array( 'filename' => 'evil.php' ) );
	mc_ability_assert( is_wp_error( $evil ) && 'dangerous_function' === $evil->get_error_code(), 'enable refuses eval' );
	mc_ability_assert( is_file( $dir . '/evil.disabled.php' ) && ! is_file( $dir . '/evil.php' ), 'refused enable leaves the file disabled' );

	$enabled = wp_get_ability( 'rf-site-functionality/enable-snippet' )->execute( array( 'filename' => 'round.php' ) );
	mc_ability_assert( is_array( $enabled ) && 'enabled' === $enabled['status'] && is_file( $dir . '/round.php' ), 'enable renames the file on' );

	$live = wp_get_ability( 'rf-site-functionality/update-snippet' )->execute(
		array(
			'filename' => 'round.php',
			'content'  => "<?php\necho 'three';\n",
		)
	);
	mc_ability_assert( is_wp_error( $live ), 'update refuses an enabled snippet' );
	mc_ability_assert( false === strpos( file_get_contents( $dir . '/round.php' ), 'three' ), 'refused update leaves the enabled source' );

	$disabled = wp_get_ability( 'rf-site-functionality/disable-snippet' )->execute( array( 'filename' => 'round.php' ) );
	mc_ability_assert( is_array( $disabled ) && 'disabled' === $disabled['status'], 'disable renames the file off' );

	file_put_contents( $dir . '/round.error.php', 'boom on line 1' );
	$deleted = wp_get_ability( 'rf-site-functionality/delete-snippet' )->execute( array( 'filename' => 'round.php' ) );
	mc_ability_assert( is_array( $deleted ) && 'deleted' === $deleted['status'], 'delete returns deleted' );
	mc_ability_assert( ! is_file( $dir . '/round.php' ) && ! is_file( $dir . '/round.disabled.php' ) && ! is_file( $dir . '/round.error.php' ), 'delete removes the snippet and the error note' );
	mc_ability_assert( $other === file_get_contents( $dir . '/other.php' ), 'other snippet is unchanged after the round trip' );
	mc_ability_assert( 'original-config' === file_get_contents( $sentinel ), 'sentinel file is unchanged after the round trip' );

	// --- Migration abilities tests (#5) ---
	require_once dirname( __DIR__ ) . '/includes/migrations/class-rf-site-functionality-code-snippets-source.php';
	require_once dirname( __DIR__ ) . '/includes/migrations/class-rf-site-functionality-migrator.php';

	$wpdb->query(
		"CREATE TABLE `{$tmp_table}` (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			name tinytext NOT NULL,
			description text NOT NULL,
			code longtext NOT NULL,
			tags longtext NOT NULL,
			scope varchar(15) NOT NULL DEFAULT 'global',
			priority smallint(6) NOT NULL DEFAULT 10,
			active tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY (id)
		)"
	);

	$seed_rows = array(
		array(
			'name'        => 'GF Media Upload',
			'description' => 'Loads core image.php helper',
			'code'        => "require_once ABSPATH . 'wp-admin/includes/image.php';\nfunction wppt_demo_helper() { return 1; }",
			'tags'        => 'forms, media',
			'scope'       => 'global',
			'priority'    => 10,
			'active'      => 1,
		),
		array(
			'name'        => 'Frontend Guarded Helper',
			'description' => 'Already guarded function',
			'code'        => "if ( ! function_exists( 'wppt_guarded_fn' ) ) {\n\tfunction wppt_guarded_fn() { return true; }\n}",
			'tags'        => 'frontend',
			'scope'       => 'front-end',
			'priority'    => 5,
			'active'      => 1,
		),
		array(
			'name'        => 'Admin Priority Clamp',
			'description' => 'Admin tweak',
			'code'        => "add_action( 'admin_init', static function () {} );",
			'tags'        => '',
			'scope'       => 'admin',
			'priority'    => 250,
			'active'      => 1,
		),
		array(
			'name'        => 'Promo Banner',
			'description' => 'Content snippet',
			'code'        => '<div class="promo">Hello</div>',
			'tags'        => 'promo',
			'scope'       => 'content',
			'priority'    => 10,
			'active'      => 1,
		),
		array(
			'name'        => 'One Time Fix',
			'description' => 'Single use',
			'code'        => "update_option( 'demo', 1 );",
			'tags'        => '',
			'scope'       => 'single-use',
			'priority'    => 10,
			'active'      => 1,
		),
		array(
			'name'        => 'Broken Eval Snippet',
			'description' => 'Must fail lint',
			'code'        => "eval( 'echo 1;' );",
			'tags'        => '',
			'scope'       => 'global',
			'priority'    => 10,
			'active'      => 1,
		),
		array(
			'name'        => 'Other',
			'description' => 'Collides with enabled other.php',
			'code'        => "add_action( 'init', static function () {} );",
			'tags'        => '',
			'scope'       => 'global',
			'priority'    => 10,
			'active'      => 1,
		),
		array(
			'name'        => 'Staged Dup',
			'description' => 'Collides with disabled staged-dup.disabled.php',
			'code'        => "add_action( 'init', static function () { return 'updated'; } );",
			'tags'        => '',
			'scope'       => 'global',
			'priority'    => 10,
			'active'      => 1,
		),
		array(
			'name'        => 'Inactive Old Snippet',
			'description' => 'Not active',
			'code'        => "add_action( 'init', static function () {} );",
			'tags'        => '',
			'scope'       => 'global',
			'priority'    => 10,
			'active'      => 0,
		),
	);

	$seed_ids = array();
	foreach ( $seed_rows as $seed ) {
		$wpdb->insert( $tmp_table, $seed );
		$seed_ids[ $seed['name'] ] = (int) $wpdb->insert_id;
	}

	file_put_contents( $dir . '/staged-dup.disabled.php', "<?php\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n// old\n" );

	$cs_source = new Rf_Site_Functionality_Code_Snippets_Source( $wpdb, $tmp_table );
	add_filter(
		'rf_site_functionality_migration_sources',
		static function () use ( $cs_source ) {
			return array( 'code-snippets' => $cs_source );
		}
	);

	// 1. inspect-migration-source (zero writes).
	$plan = wp_get_ability( 'rf-site-functionality/inspect-migration-source' )->execute( array() );
	if ( is_wp_error( $plan ) ) {
		fwrite( STDERR, 'inspect error: ' . $plan->get_error_code() . ' ' . $plan->get_error_message() . "\n" );
	}
	mc_ability_assert( is_array( $plan ) && true === $plan['available'], 'inspect reports source available' );
	mc_ability_assert( 8 === $plan['counts']['total'] && 8 === $plan['counts']['active'], 'inspect active_only defaults to active rows only' );
	mc_ability_assert( 4 === $plan['counts']['ready'], 'inspect counts 4 ready snippets' );
	mc_ability_assert( 1 === $plan['counts']['blocked'], 'inspect counts 1 lint-blocked snippet' );
	mc_ability_assert( 1 === $plan['counts']['unsupported'], 'inspect counts 1 unsupported snippet' );
	mc_ability_assert( 2 === $plan['counts']['conflicts'], 'inspect counts 2 conflicting snippets' );
	mc_ability_assert( ! is_file( $dir . '/gf-media-upload.disabled.php' ), 'inspect writes no files' );

	$by_name = array();
	foreach ( $plan['snippets'] as $item ) {
		$by_name[ $item['name'] ] = $item;
	}
	mc_ability_assert( 'pass' === $by_name['GF Media Upload']['lint_status'], 'core include snippet passes pre-flight lint' );
	mc_ability_assert( in_array( 'declares_named_functions', $by_name['GF Media Upload']['warnings'], true ), 'unguarded T_FUNCTION emits declares_named_functions warning' );
	mc_ability_assert( in_array( 'wppt_demo_helper', $by_name['GF Media Upload']['declared_functions'], true ), 'unguarded function name is reported' );
	mc_ability_assert( ! in_array( 'declares_named_functions', $by_name['Frontend Guarded Helper']['warnings'], true ), 'function_exists-guarded function does not warn' );
	mc_ability_assert( 'frontend-only' === $by_name['Frontend Guarded Helper']['mapped_header']['run_context'], 'front-end maps to frontend-only' );
	mc_ability_assert( 'admin-only' === $by_name['Admin Priority Clamp']['mapped_header']['run_context'] && 100 === $by_name['Admin Priority Clamp']['mapped_header']['priority'], 'admin maps to admin-only and clamps priority to 100' );
	mc_ability_assert( 'content' === $by_name['Promo Banner']['mapped_header']['type'] && in_array( 'shortcode_syntax_changes', $by_name['Promo Banner']['warnings'], true ), 'content scope maps to Type: content with shortcode warning' );
	mc_ability_assert( 'skip_unsupported' === $by_name['One Time Fix']['action'], 'single-use is marked skip_unsupported' );
	mc_ability_assert( 'skip_lint' === $by_name['Broken Eval Snippet']['action'] && 'fail' === $by_name['Broken Eval Snippet']['lint_status'], 'eval snippet is marked skip_lint' );

	// 2. migrate-snippets defaults (dry_run: true -> zero writes).
	$dry = wp_get_ability( 'rf-site-functionality/migrate-snippets' )->execute( array() );
	if ( is_wp_error( $dry ) ) {
		fwrite( STDERR, 'dry migrate error: ' . $dry->get_error_code() . ' ' . $dry->get_error_message() . "\n" );
	}
	mc_ability_assert( is_array( $dry ) && true === $dry['dry_run'] && 4 === $dry['summary']['migrated'], 'migrate defaults to dry_run: true' );
	mc_ability_assert( ! is_file( $dir . '/gf-media-upload.disabled.php' ) && ! is_file( $dir . '/gf-media-upload.php' ), 'dry_run writes nothing to disk' );

	// 3. Stage snippets disabled (dry_run: false, cutover: false).
	$staged = wp_get_ability( 'rf-site-functionality/migrate-snippets' )->execute(
		array(
			'dry_run' => false,
		)
	);
	mc_ability_assert( is_array( $staged ) && 4 === $staged['summary']['migrated'] && 0 === $staged['summary']['enabled'] && 4 === $staged['summary']['skipped'], 'stage writes 4 disabled files and skips 4' );
	mc_ability_assert( is_file( $dir . '/gf-media-upload.disabled.php' ) && ! is_file( $dir . '/gf-media-upload.php' ), 'staged snippet lands as .disabled.php' );
	$gf_src = (string) file_get_contents( $dir . '/gf-media-upload.disabled.php' );
	mc_ability_assert( false !== strpos( $gf_src, "defined( 'ABSPATH' )" ) && false !== strpos( $gf_src, 'Migrated-From: code-snippets #' . $seed_ids['GF Media Upload'] ), 'staged file has ABSPATH guard and Migrated-From provenance header' );
	mc_ability_assert( ! is_file( $dir . '/broken-eval-snippet.disabled.php' ) && ! is_file( $dir . '/one-time-fix.disabled.php' ), 'lint-failing and unsupported snippets are not written' );
	$active_count_after_stage = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$tmp_table}` WHERE active = 1" );
	mc_ability_assert( 8 === $active_count_after_stage, 'cutover: false leaves wp_snippets untouched' );

	// 4. Conflict policies: rename and overwrite (disabled allowed, enabled refused).
	$renamed = wp_get_ability( 'rf-site-functionality/migrate-snippets' )->execute(
		array(
			'dry_run'     => false,
			'on_conflict' => 'rename',
			'snippet_ids' => array( $seed_ids['Other'] ),
		)
	);
	mc_ability_assert( is_array( $renamed ) && 1 === $renamed['summary']['migrated'] && 'other-2.php' === $renamed['results'][0]['target_filename'] && is_file( $dir . '/other-2.disabled.php' ), 'on_conflict: rename creates other-2.disabled.php' );

	$overwritten = wp_get_ability( 'rf-site-functionality/migrate-snippets' )->execute(
		array(
			'dry_run'     => false,
			'on_conflict' => 'overwrite',
			'snippet_ids' => array( $seed_ids['Other'], $seed_ids['Staged Dup'] ),
		)
	);
	mc_ability_assert( is_array( $overwritten ) && 1 === $overwritten['summary']['migrated'] && 1 === $overwritten['summary']['skipped'], 'on_conflict: overwrite updates disabled file and refuses enabled file' );
	mc_ability_assert( $other === file_get_contents( $dir . '/other.php' ), 'enabled other.php is untouched by overwrite' );
	mc_ability_assert( false !== strpos( (string) file_get_contents( $dir . '/staged-dup.disabled.php' ), 'updated' ), 'disabled staged-dup.disabled.php is overwritten' );

	// 5. Atomic cutover: deactivates active source rows + evicts Code Snippets object cache BEFORE enabling migrated files; leaves inactive/failed rows and unrelated cache untouched.
	unlink( $dir . '/gf-media-upload.disabled.php' );
	$cs_cache_key_active = "active_snippets_global_single-use_front-end_{$tmp_table}";
	$cs_cache_key_all    = "all_snippets_{$tmp_table}";
	wp_cache_set( $cs_cache_key_active, array( 'stale-row' ), 'code_snippets' );
	wp_cache_set( $cs_cache_key_all, array( 'stale-all' ), 'code_snippets' );
	wp_cache_set( 'unrelated_sentinel_key', 'stay-warm', 'rf_unrelated_group' );
	if ( defined( '\\Code_Snippets\\CACHE_GROUP' ) ) {
		wp_cache_set( $cs_cache_key_active, array( 'stale-versioned-row' ), constant( '\\Code_Snippets\\CACHE_GROUP' ) );
	}
	$cutover_res = wp_get_ability( 'rf-site-functionality/migrate-snippets' )->execute(
		array(
			'dry_run'     => false,
			'active_only' => false,
			'cutover'     => true,
			'snippet_ids' => array( $seed_ids['GF Media Upload'], $seed_ids['Broken Eval Snippet'], $seed_ids['Inactive Old Snippet'] ),
		)
	);
	mc_ability_assert( is_array( $cutover_res ) && 2 === $cutover_res['summary']['migrated'] && 1 === $cutover_res['summary']['enabled'] && 1 === $cutover_res['summary']['source_deactivated'] && 1 === $cutover_res['summary']['skipped'], 'cutover enables active migrated snippet, stages inactive disabled, skips lint failure' );
	mc_ability_assert( is_file( $dir . '/gf-media-upload.php' ) && ! is_file( $dir . '/gf-media-upload.disabled.php' ), 'cutover enables gf-media-upload.php' );
	mc_ability_assert( is_file( $dir . '/inactive-old-snippet.disabled.php' ) && ! is_file( $dir . '/inactive-old-snippet.php' ), 'cutover leaves inactive source snippet disabled' );
	$gf_active_db   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT active FROM `{$tmp_table}` WHERE id = %d", $seed_ids['GF Media Upload'] ) );
	$eval_active_db = (int) $wpdb->get_var( $wpdb->prepare( "SELECT active FROM `{$tmp_table}` WHERE id = %d", $seed_ids['Broken Eval Snippet'] ) );
	mc_ability_assert( 0 === $gf_active_db, 'cutover flips migrated active source row to active = 0' );
	mc_ability_assert( 1 === $eval_active_db, 'cutover leaves lint-failing source row untouched' );
	mc_ability_assert( false === wp_cache_get( $cs_cache_key_active, 'code_snippets' ) && false === wp_cache_get( $cs_cache_key_all, 'code_snippets' ), 'cutover evicts Code Snippets object cache entries' );
	if ( defined( '\\Code_Snippets\\CACHE_GROUP' ) ) {
		mc_ability_assert( false === wp_cache_get( $cs_cache_key_active, constant( '\\Code_Snippets\\CACHE_GROUP' ) ), 'cutover evicts version-scoped Code Snippets cache group' );
	}
	mc_ability_assert( 'stay-warm' === wp_cache_get( 'unrelated_sentinel_key', 'rf_unrelated_group' ), 'cutover preserves unrelated object cache groups' );

	// 6. Rollback safety: if source deactivation fails, migrated file stays disabled (never dual-active).
	$failing_adapter = new class() implements Rf_Site_Functionality_Migration_Source {
		public function get_slug() {
			return 'failing-source';
		}
		public function get_label() {
			return 'Failing Source';
		}
		public function is_available() {
			return true;
		}
		public function list_snippets( $active_only = true, $ids = array() ) {
			return array(
				array(
					'id'          => 99,
					'name'        => 'Cutover Safety Test',
					'description' => 'Should stay disabled if deactivation fails',
					'code'        => 'function wppt_never_duplicate() { return 1; }',
					'scope'       => 'global',
					'priority'    => 10,
					'active'      => true,
					'tags'        => '',
				),
			);
		}
		public function deactivate_snippet( $id ) {
			return false;
		}
		public function map_scope( $scope ) {
			return array(
				'run_context' => 'everywhere',
				'type'        => 'php',
				'hook'        => '',
				'supported'   => true,
				'warnings'    => array(),
			);
		}
	};
	$rollback_migrator = new Rf_Site_Functionality_Migrator( $store, array( $failing_adapter ) );
	$rollback_res      = $rollback_migrator->migrate(
		'failing-source',
		array(
			'dry_run' => false,
			'cutover' => true,
		)
	);
	mc_ability_assert( 'migrated_cutover_failed' === $rollback_res['results'][0]['outcome'], 'failed source deactivation reports migrated_cutover_failed' );
	mc_ability_assert( is_file( $dir . '/cutover-safety-test.disabled.php' ) && ! is_file( $dir . '/cutover-safety-test.php' ), 'failed source deactivation keeps migrated file disabled to prevent dual execution' );

	$abilities = array();
	foreach ( $seen as $change ) {
		if ( isset( $change['ability'] ) ) {
			$abilities[] = $change['ability'];
		}
		mc_ability_assert( isset( $change['user_id'] ) && (int) $change['user_id'] === (int) $user_id, 'change record has the tester user' );
	}
	mc_ability_assert( in_array( 'rf-site-functionality/create-snippet', $abilities, true ), 'create fires the change action' );
	mc_ability_assert( in_array( 'rf-site-functionality/delete-snippet', $abilities, true ), 'delete fires the change action' );
	mc_ability_assert( in_array( 'rf-site-functionality/migrate-snippets', $abilities, true ), 'migrate-snippets fires the change action' );
} finally {
	$wpdb->query( "DROP TABLE IF EXISTS `{$tmp_table}`" );
	if ( $user_id && ! is_wp_error( $user_id ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user_id );
	}
	remove_role( $role );
	mc_ability_rrmdir( $dir );
	if ( is_file( $sentinel ) ) {
		unlink( $sentinel );
	}
}

if ( $GLOBALS['mc_ability_failed'] > 0 ) {
	fwrite( STDERR, "{$GLOBALS['mc_ability_failed']} assertion(s) failed\n" );
	exit( 1 );
}
fwrite( STDOUT, "abilities ok\n" );
