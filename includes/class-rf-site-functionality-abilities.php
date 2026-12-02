<?php
/**
 * Abilities API registration for snippet files.
 *
 * @package    Rf_Site_Functionality
 * @subpackage Rf_Site_Functionality/includes
 */

/**
 * Registers snippet abilities and the capabilities that gate them.
 *
 * @since 1.2.0
 */
class Rf_Site_Functionality_Abilities {

	/**
	 * Hook registration, the REST lock, and the capability upgrade.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public static function register() {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_grant_caps' ), 20 );
		add_filter( 'wp_register_ability_args', array( __CLASS__, 'force_rest_off' ), 1000, 2 );
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	/**
	 * Give Administrator the snippet capabilities once per upgrade.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public static function maybe_grant_caps() {
		if ( '1' === (string) get_option( 'rf_site_functionality_caps_version' ) ) {
			return;
		}
		self::grant_caps();
	}

	/**
	 * Add the snippet capabilities to the Administrator role.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public static function grant_caps() {
		$role = get_role( 'administrator' );
		if ( $role ) {
			$role->add_cap( 'read_mc_snippets' );
			$role->add_cap( 'edit_mc_snippets' );
			$role->add_cap( 'delete_mc_snippets' );
		}
		update_option( 'rf_site_functionality_caps_version', '1' );
	}

	/**
	 * Keep these abilities off the Abilities REST API.
	 *
	 * @since 1.2.0
	 * @param array<string, mixed> $args Ability arguments.
	 * @param string               $name Ability ID.
	 * @return array<string, mixed>
	 */
	public static function force_rest_off( $args, $name ) {
		if ( ! is_string( $name ) || 0 !== strpos( $name, 'rf-site-functionality/' ) ) {
			return $args;
		}
		if ( ! isset( $args['meta'] ) || ! is_array( $args['meta'] ) ) {
			$args['meta'] = array();
		}
		$args['meta']['show_in_rest'] = false;
		return $args;
	}

	/**
	 * @since 1.2.0
	 * @return void
	 */
	public static function register_category() {
		wp_register_ability_category(
			'rf-site-functionality',
			array(
				'label'       => __( 'Site Functionality', 'rf-site-functionality' ),
				'description' => __( 'List, read, and change file-based snippets.', 'rf-site-functionality' ),
			)
		);
	}

	/**
	 * @since 1.2.0
	 * @return void
	 */
	public static function register_abilities() {
		self::register_list();
		self::register_get();
		self::register_enable();
		self::register_disable();
		self::register_create();
		self::register_update();
		self::register_delete();
		self::register_inspect_migration_source();
		self::register_migrate_snippets();
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_read( $input = null ) {
		unset( $input );
		return current_user_can( 'read_mc_snippets' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Added in grant_caps().
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_edit( $input = null ) {
		unset( $input );
		return current_user_can( 'edit_mc_snippets' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Added in grant_caps().
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_delete( $input = null ) {
		unset( $input );
		return current_user_can( 'delete_mc_snippets' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Added in grant_caps().
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return array<int, array<string, string>>|WP_Error
	 */
	public static function execute_list( $input = null ) {
		$args   = self::args( $input );
		$status = '';
		if ( array_key_exists( 'status', $args ) && null !== $args['status'] && '' !== $args['status'] ) {
			$status = (string) $args['status'];
		}
		return self::store()->list_rows( $status );
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_get( $input = null ) {
		$filename = self::filename_from( $input );
		if ( is_wp_error( $filename ) ) {
			return $filename;
		}
		return self::present_read( self::store()->read( $filename ) );
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return array{filename: string, status: string}|WP_Error
	 */
	public static function execute_enable( $input = null ) {
		$filename = self::filename_from( $input );
		if ( is_wp_error( $filename ) ) {
			return $filename;
		}
		$store = self::store();
		$read  = $store->read( $filename );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		if ( 'enabled' !== $read['status'] ) {
			require_once __DIR__ . '/class-rf-site-functionality-php-lint.php';
			$lint = Rf_Site_Functionality_Php_Lint::check( $read['content'] );
			if ( is_wp_error( $lint ) ) {
				return $lint;
			}
			if ( ! $store->enable( $read['filename'] ) ) {
				return new WP_Error( 'rf_site_functionality_snippet_data_unavailable', __( 'Unable to enable the snippet.', 'rf-site-functionality' ) );
			}
		}
		self::changed( 'rf-site-functionality/enable-snippet', $read['filename'] );
		return array(
			'filename' => $read['filename'],
			'status'   => 'enabled',
		);
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return array{filename: string, status: string}|WP_Error
	 */
	public static function execute_disable( $input = null ) {
		$filename = self::filename_from( $input );
		if ( is_wp_error( $filename ) ) {
			return $filename;
		}
		$store = self::store();
		$read  = $store->read( $filename );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		if ( ! $store->disable( $read['filename'] ) ) {
			return new WP_Error( 'rf_site_functionality_snippet_data_unavailable', __( 'Unable to disable the snippet.', 'rf-site-functionality' ) );
		}
		self::changed( 'rf-site-functionality/disable-snippet', $read['filename'] );
		return array(
			'filename' => $read['filename'],
			'status'   => 'disabled',
		);
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return array{filename: string, status: string}|WP_Error
	 */
	public static function execute_create( $input = null ) {
		$filename = self::filename_from( $input );
		if ( is_wp_error( $filename ) ) {
			return $filename;
		}
		$content = self::content_from( $input );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		$result = self::store()->create( $filename, $content );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::changed( 'rf-site-functionality/create-snippet', $result['filename'] );
		return $result;
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return array{filename: string, status: string}|WP_Error
	 */
	public static function execute_update( $input = null ) {
		$filename = self::filename_from( $input );
		if ( is_wp_error( $filename ) ) {
			return $filename;
		}
		$content = self::content_from( $input );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		$result = self::store()->update( $filename, $content );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::changed( 'rf-site-functionality/update-snippet', $result['filename'] );
		return $result;
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return array{filename: string, status: string}|WP_Error
	 */
	public static function execute_delete( $input = null ) {
		$filename = self::filename_from( $input );
		if ( is_wp_error( $filename ) ) {
			return $filename;
		}
		$result = self::store()->delete( $filename );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::changed( 'rf-site-functionality/delete-snippet', $result['filename'] );
		return $result;
	}

	/**
	 * @since 2.3.0
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_inspect_migration_source( $input = null ) {
		$args        = self::args( $input );
		$source      = isset( $args['source'] ) && is_string( $args['source'] ) && '' !== trim( $args['source'] ) ? trim( $args['source'] ) : 'code-snippets';
		$active_only = array_key_exists( 'active_only', $args ) ? (bool) $args['active_only'] : true;
		$snippet_ids = isset( $args['snippet_ids'] ) && is_array( $args['snippet_ids'] ) ? $args['snippet_ids'] : array();

		return self::migrator()->inspect(
			$source,
			array(
				'active_only' => $active_only,
				'snippet_ids' => $snippet_ids,
			)
		);
	}

	/**
	 * @since 2.3.0
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_migrate_snippets( $input = null ) {
		$args        = self::args( $input );
		$source      = isset( $args['source'] ) && is_string( $args['source'] ) && '' !== trim( $args['source'] ) ? trim( $args['source'] ) : 'code-snippets';
		$active_only = array_key_exists( 'active_only', $args ) ? (bool) $args['active_only'] : true;
		$snippet_ids = isset( $args['snippet_ids'] ) && is_array( $args['snippet_ids'] ) ? $args['snippet_ids'] : array();
		$dry_run     = array_key_exists( 'dry_run', $args ) ? (bool) $args['dry_run'] : true;
		$on_conflict = isset( $args['on_conflict'] ) && is_string( $args['on_conflict'] ) && '' !== $args['on_conflict'] ? $args['on_conflict'] : 'skip';
		$cutover     = array_key_exists( 'cutover', $args ) ? (bool) $args['cutover'] : false;

		return self::migrator()->migrate(
			$source,
			array(
				'active_only' => $active_only,
				'snippet_ids' => $snippet_ids,
				'dry_run'     => $dry_run,
				'on_conflict' => $on_conflict,
				'cutover'     => $cutover,
			),
			static function ( $filename ) {
				self::changed( 'rf-site-functionality/migrate-snippets', $filename );
			}
		);
	}

	/**
	 * Snippet store for ability calls.
	 *
	 * @since 1.2.0
	 * @return Rf_Site_Functionality_Snippet_Store
	 */
	public static function store() {
		/**
		 * Filters the snippet store used by abilities.
		 *
		 * @since 1.2.0
		 *
		 * @param Rf_Site_Functionality_Snippet_Store|null $store Store instance. Null uses the default directory.
		 */
		$store = apply_filters( 'rf_site_functionality_snippet_store', null );
		if ( $store instanceof Rf_Site_Functionality_Snippet_Store ) {
			return $store;
		}
		return new Rf_Site_Functionality_Snippet_Store();
	}

	/**
	 * Migrator instance backed by the active snippet store.
	 *
	 * @since 2.3.0
	 * @return Rf_Site_Functionality_Migrator
	 */
	private static function migrator() {
		require_once __DIR__ . '/migrations/class-rf-site-functionality-migrator.php';
		return new Rf_Site_Functionality_Migrator( self::store() );
	}

	/**
	 * @since 1.2.0
	 * @return void
	 */
	private static function register_list() {
		wp_register_ability(
			'rf-site-functionality/list-snippets',
			array(
				'label'               => __( 'List snippets', 'rf-site-functionality' ),
				'description'         => __( 'Lists snippet files with filename, status, type, and run context.', 'rf-site-functionality' ),
				'category'            => 'rf-site-functionality',
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(
						'status' => array(
							'type'        => 'string',
							'enum'        => array( 'enabled', 'disabled' ),
							'description' => __( 'Limit the list to enabled or disabled snippets.', 'rf-site-functionality' ),
						),
					),
				),
				'output_schema'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'filename'    => array( 'type' => 'string' ),
							'status'      => array(
								'type' => 'string',
								'enum' => array( 'enabled', 'disabled' ),
							),
							'type'        => array( 'type' => 'string' ),
							'run_context' => array( 'type' => 'string' ),
						),
					),
				),
				'meta'                => self::meta( true, false, true ),
				'permission_callback' => array( __CLASS__, 'can_read' ),
				'execute_callback'    => array( __CLASS__, 'execute_list' ),
			)
		);
	}

	/**
	 * @since 1.2.0
	 * @return void
	 */
	private static function register_get() {
		wp_register_ability(
			'rf-site-functionality/get-snippet',
			array(
				'label'               => __( 'Read snippet', 'rf-site-functionality' ),
				'description'         => __( 'Returns one snippet source file and its parsed header.', 'rf-site-functionality' ),
				'category'            => 'rf-site-functionality',
				'input_schema'        => self::filename_schema(),
				'output_schema'       => self::read_schema(),
				'meta'                => self::meta( true, false, true ),
				'permission_callback' => array( __CLASS__, 'can_read' ),
				'execute_callback'    => array( __CLASS__, 'execute_get' ),
			)
		);
	}

	/**
	 * @since 1.2.0
	 * @return void
	 */
	private static function register_enable() {
		wp_register_ability(
			'rf-site-functionality/enable-snippet',
			array(
				'label'               => __( 'Enable snippet', 'rf-site-functionality' ),
				'description'         => __( 'Enables a disabled snippet after the source passes the PHP lint check.', 'rf-site-functionality' ),
				'category'            => 'rf-site-functionality',
				'input_schema'        => self::filename_schema(),
				'output_schema'       => self::status_schema( array( 'enabled' ) ),
				'meta'                => self::meta( false, true, true ),
				'permission_callback' => array( __CLASS__, 'can_edit' ),
				'execute_callback'    => array( __CLASS__, 'execute_enable' ),
			)
		);
	}

	/**
	 * @since 1.2.0
	 * @return void
	 */
	private static function register_disable() {
		wp_register_ability(
			'rf-site-functionality/disable-snippet',
			array(
				'label'               => __( 'Disable snippet', 'rf-site-functionality' ),
				'description'         => __( 'Disables a snippet by renaming it so it does not run.', 'rf-site-functionality' ),
				'category'            => 'rf-site-functionality',
				'input_schema'        => self::filename_schema(),
				'output_schema'       => self::status_schema( array( 'disabled' ) ),
				'meta'                => self::meta( false, false, true ),
				'permission_callback' => array( __CLASS__, 'can_edit' ),
				'execute_callback'    => array( __CLASS__, 'execute_disable' ),
			)
		);
	}

	/**
	 * @since 1.2.0
	 * @return void
	 */
	private static function register_create() {
		wp_register_ability(
			'rf-site-functionality/create-snippet',
			array(
				'label'               => __( 'Create snippet', 'rf-site-functionality' ),
				'description'         => __( 'Creates a snippet file in the disabled state.', 'rf-site-functionality' ),
				'category'            => 'rf-site-functionality',
				'input_schema'        => self::write_schema(),
				'output_schema'       => self::status_schema( array( 'disabled' ) ),
				'meta'                => self::meta( false, false, false ),
				'permission_callback' => array( __CLASS__, 'can_edit' ),
				'execute_callback'    => array( __CLASS__, 'execute_create' ),
			)
		);
	}

	/**
	 * @since 1.2.0
	 * @return void
	 */
	private static function register_update() {
		wp_register_ability(
			'rf-site-functionality/update-snippet',
			array(
				'label'               => __( 'Update snippet', 'rf-site-functionality' ),
				'description'         => __( 'Replaces the source of a disabled snippet.', 'rf-site-functionality' ),
				'category'            => 'rf-site-functionality',
				'input_schema'        => self::write_schema(),
				'output_schema'       => self::status_schema( array( 'disabled' ) ),
				'meta'                => self::meta( false, true, true ),
				'permission_callback' => array( __CLASS__, 'can_edit' ),
				'execute_callback'    => array( __CLASS__, 'execute_update' ),
			)
		);
	}

	/**
	 * @since 1.2.0
	 * @return void
	 */
	private static function register_delete() {
		wp_register_ability(
			'rf-site-functionality/delete-snippet',
			array(
				'label'               => __( 'Delete snippet', 'rf-site-functionality' ),
				'description'         => __( 'Deletes one snippet file.', 'rf-site-functionality' ),
				'category'            => 'rf-site-functionality',
				'input_schema'        => self::filename_schema(),
				'output_schema'       => self::status_schema( array( 'deleted' ) ),
				'meta'                => self::meta( false, true, false ),
				'permission_callback' => array( __CLASS__, 'can_delete' ),
				'execute_callback'    => array( __CLASS__, 'execute_delete' ),
			)
		);
	}

	/**
	 * @since 2.3.0
	 * @return void
	 */
	private static function register_inspect_migration_source() {
		wp_register_ability(
			'rf-site-functionality/inspect-migration-source',
			array(
				'label'               => __( 'Inspect migration source', 'rf-site-functionality' ),
				'description'         => __( 'Previews snippets from a supported source plugin with mapped headers, PHP lint results, filename conflict checks, and warnings without writing files or modifying the database.', 'rf-site-functionality' ),
				'category'            => 'rf-site-functionality',
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(
						'source'      => array(
							'type'        => 'string',
							'default'     => 'code-snippets',
							'description' => __( 'Migration source slug (default: code-snippets).', 'rf-site-functionality' ),
						),
						'active_only' => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => __( 'Limit inspection to active source snippets.', 'rf-site-functionality' ),
						),
						'snippet_ids' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'description' => __( 'Optional list of source snippet IDs to inspect.', 'rf-site-functionality' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'source'    => array( 'type' => 'string' ),
						'label'     => array( 'type' => 'string' ),
						'available' => array( 'type' => 'boolean' ),
						'counts'    => array(
							'type'       => 'object',
							'properties' => array(
								'total'       => array( 'type' => 'integer' ),
								'active'      => array( 'type' => 'integer' ),
								'ready'       => array( 'type' => 'integer' ),
								'blocked'     => array( 'type' => 'integer' ),
								'unsupported' => array( 'type' => 'integer' ),
								'conflicts'   => array( 'type' => 'integer' ),
							),
						),
						'snippets'  => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'source_id'          => array( 'type' => 'integer' ),
									'name'               => array( 'type' => 'string' ),
									'active'             => array( 'type' => 'boolean' ),
									'source_scope'       => array( 'type' => 'string' ),
									'target_filename'    => array( 'type' => 'string' ),
									'conflict'           => array( 'type' => 'boolean' ),
									'existing_status'    => array( 'type' => 'string' ),
									'mapped_header'      => array(
										'type'       => 'object',
										'properties' => array(
											'run_context' => array( 'type' => 'string' ),
											'priority'    => array( 'type' => 'integer' ),
											'type'        => array( 'type' => 'string' ),
											'hook'        => array( 'type' => 'string' ),
											'tags'        => array( 'type' => 'string' ),
										),
									),
									'lint_status'        => array(
										'type' => 'string',
										'enum' => array( 'pass', 'fail', 'skipped' ),
									),
									'lint_error'         => array( 'type' => 'string' ),
									'warnings'           => array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
									'declared_functions' => array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
									'action'             => array(
										'type' => 'string',
										'enum' => array( 'migrate', 'skip_unsupported', 'skip_lint', 'conflict' ),
									),
								),
							),
						),
					),
				),
				'meta'                => self::meta( true, false, true ),
				'permission_callback' => array( __CLASS__, 'can_read' ),
				'execute_callback'    => array( __CLASS__, 'execute_inspect_migration_source' ),
			)
		);
	}

	/**
	 * @since 2.3.0
	 * @return void
	 */
	private static function register_migrate_snippets() {
		wp_register_ability(
			'rf-site-functionality/migrate-snippets',
			array(
				'label'               => __( 'Migrate snippets', 'rf-site-functionality' ),
				'description'         => __( 'Migrates snippets from a supported source plugin into Site Functionality files. Defaults to dry_run: true and stages written files as disabled unless cutover: true is explicitly requested.', 'rf-site-functionality' ),
				'category'            => 'rf-site-functionality',
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(
						'source'      => array(
							'type'        => 'string',
							'default'     => 'code-snippets',
							'description' => __( 'Migration source slug (default: code-snippets).', 'rf-site-functionality' ),
						),
						'active_only' => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => __( 'Limit migration to active source snippets.', 'rf-site-functionality' ),
						),
						'snippet_ids' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'description' => __( 'Optional list of source snippet IDs to migrate.', 'rf-site-functionality' ),
						),
						'dry_run'     => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => __( 'When true (default), previews actions without writing files or modifying source rows.', 'rf-site-functionality' ),
						),
						'on_conflict' => array(
							'type'        => 'string',
							'enum'        => array( 'skip', 'rename', 'overwrite' ),
							'default'     => 'skip',
							'description' => __( 'How to handle existing target filenames: skip (default), rename, or overwrite (disabled targets only).', 'rf-site-functionality' ),
						),
						'cutover'     => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'When true (with dry_run: false), deactivates each migrated active source row before enabling its new snippet file.', 'rf-site-functionality' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'source'      => array( 'type' => 'string' ),
						'dry_run'     => array( 'type' => 'boolean' ),
						'cutover'     => array( 'type' => 'boolean' ),
						'on_conflict' => array( 'type' => 'string' ),
						'summary'     => array(
							'type'       => 'object',
							'properties' => array(
								'total'              => array( 'type' => 'integer' ),
								'migrated'           => array( 'type' => 'integer' ),
								'enabled'            => array( 'type' => 'integer' ),
								'source_deactivated' => array( 'type' => 'integer' ),
								'skipped'            => array( 'type' => 'integer' ),
								'errors'             => array( 'type' => 'integer' ),
							),
						),
						'results'     => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'source_id'          => array( 'type' => 'integer' ),
									'name'               => array( 'type' => 'string' ),
									'target_filename'    => array( 'type' => 'string' ),
									'outcome'            => array( 'type' => 'string' ),
									'status'             => array(
										'type' => 'string',
										'enum' => array( 'none', 'disabled', 'enabled' ),
									),
									'source_deactivated' => array( 'type' => 'boolean' ),
									'warnings'           => array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
									'error'              => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'meta'                => self::meta( false, true, false ),
				'permission_callback' => array( __CLASS__, 'can_edit' ),
				'execute_callback'    => array( __CLASS__, 'execute_migrate_snippets' ),
			)
		);
	}

	/**
	 * @since 1.2.0
	 * @param bool $reads_only  Whether the ability leaves files unchanged.
	 * @param bool $destructive Whether the ability can remove or replace running code.
	 * @param bool $idempotent  Whether repeating the same call has no further effect.
	 * @return array<string, mixed>
	 */
	private static function meta( $reads_only, $destructive, $idempotent ) {
		return array(
			'show_in_rest' => false,
			'mcp'          => array(
				'public' => true,
				'type'   => 'tool',
			),
			'annotations'  => array(
				'readonly'    => $reads_only,
				'destructive' => $destructive,
				'idempotent'  => $idempotent,
			),
		);
	}

	/**
	 * @since 1.2.0
	 * @return array<string, mixed>
	 */
	private static function filename_schema() {
		return array(
			'type'       => 'object',
			'required'   => array( 'filename' ),
			'properties' => array(
				'filename' => array(
					'type'        => 'string',
					'description' => __( 'Snippet file name, such as example.php.', 'rf-site-functionality' ),
				),
			),
		);
	}

	/**
	 * @since 1.2.0
	 * @return array<string, mixed>
	 */
	private static function write_schema() {
		$schema                          = self::filename_schema();
		$schema['required'][]            = 'content';
		$schema['properties']['content'] = array(
			'type'        => 'string',
			'description' => __( 'PHP source to write.', 'rf-site-functionality' ),
		);
		return $schema;
	}

	/**
	 * @since 1.2.0
	 * @param string[] $statuses Allowed status values.
	 * @return array<string, mixed>
	 */
	private static function status_schema( $statuses ) {
		return array(
			'type'       => 'object',
			'properties' => array(
				'filename' => array( 'type' => 'string' ),
				'status'   => array(
					'type' => 'string',
					'enum' => $statuses,
				),
			),
		);
	}

	/**
	 * @since 1.2.0
	 * @return array<string, mixed>
	 */
	private static function read_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'filename' => array( 'type' => 'string' ),
				'status'   => array(
					'type' => 'string',
					'enum' => array( 'enabled', 'disabled' ),
				),
				'content'  => array( 'type' => 'string' ),
				'header'   => array(
					'type'       => 'object',
					'properties' => array(
						'run_context'  => array( 'type' => 'string' ),
						'priority'     => array( 'type' => 'integer' ),
						'type'         => array( 'type' => 'string' ),
						'hook'         => array( 'type' => 'string' ),
						'tags'         => array( 'type' => 'string' ),
						'group'        => array( 'type' => 'string' ),
						'logged_in'    => array( 'type' => 'string' ),
						'role'         => array( 'type' => 'string' ),
						'post_type'    => array( 'type' => 'string' ),
						'url_contains' => array( 'type' => 'string' ),
						'date_before'  => array( 'type' => 'string' ),
						'date_after'   => array( 'type' => 'string' ),
					),
				),
			),
		);
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>
	 */
	private static function args( $input ) {
		if ( ! is_array( $input ) ) {
			return array();
		}
		return $input;
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return string|WP_Error
	 */
	private static function filename_from( $input ) {
		$args = self::args( $input );
		if ( ! isset( $args['filename'] ) || ! is_string( $args['filename'] ) || '' === $args['filename'] ) {
			return new WP_Error( 'rf_site_functionality_missing_filename', __( 'A filename is required.', 'rf-site-functionality' ) );
		}
		return $args['filename'];
	}

	/**
	 * @since 1.2.0
	 * @param mixed $input Ability input.
	 * @return string|WP_Error
	 */
	private static function content_from( $input ) {
		$args = self::args( $input );
		if ( ! isset( $args['content'] ) || ! is_string( $args['content'] ) ) {
			return new WP_Error( 'rf_site_functionality_missing_content', __( 'Snippet content is required.', 'rf-site-functionality' ) );
		}
		return $args['content'];
	}

	/**
	 * Drop the absolute path from a store read.
	 *
	 * @since 1.2.0
	 * @param array<string, mixed>|WP_Error $read Store read result.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function present_read( $read ) {
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		unset( $read['path'] );
		return $read;
	}

	/**
	 * Record a successful file change.
	 *
	 * @since 1.2.0
	 * @param string $ability  Ability ID.
	 * @param string $filename Snippet basename.
	 * @return void
	 */
	private static function changed( $ability, $filename ) {
		/**
		 * Fires after an ability changes a snippet file.
		 *
		 * @since 1.2.0
		 *
		 * @param array{user_id: int, ability: string, filename: string} $change Change record.
		 */
		do_action(
			'rf_site_functionality_snippet_changed',
			array(
				'user_id'  => get_current_user_id(),
				'ability'  => $ability,
				'filename' => $filename,
			)
		);
	}
}
