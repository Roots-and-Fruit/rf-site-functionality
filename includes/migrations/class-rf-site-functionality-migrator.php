<?php
/**
 * Safe snippet migration planner and runner.
 *
 * @package    Rf_Site_Functionality
 * @subpackage Rf_Site_Functionality/includes/migrations
 */

require_once __DIR__ . '/interface-rf-site-functionality-migration-source.php';
require_once __DIR__ . '/class-rf-site-functionality-code-snippets-source.php';
require_once dirname( __DIR__ ) . '/class-rf-site-functionality-snippet-store.php';
require_once dirname( __DIR__ ) . '/class-rf-site-functionality-snippet-meta.php';
require_once dirname( __DIR__ ) . '/class-rf-site-functionality-php-lint.php';

/**
 * Inspects third-party snippet sources and migrates them safely into file-based snippets.
 *
 * @since 2.3.0
 */
class Rf_Site_Functionality_Migrator {

	/**
	 * Destination snippet store.
	 *
	 * @var Rf_Site_Functionality_Snippet_Store
	 */
	private $store;

	/**
	 * Registered source adapters keyed by slug.
	 *
	 * @var array<string, Rf_Site_Functionality_Migration_Source>
	 */
	private $sources = array();

	/**
	 * @since 2.3.0
	 * @param Rf_Site_Functionality_Snippet_Store                     $store   Destination store.
	 * @param array<int|string, Rf_Site_Functionality_Migration_Source>|null $sources Optional source list override.
	 */
	public function __construct( Rf_Site_Functionality_Snippet_Store $store, $sources = null ) {
		$this->store = $store;
		if ( null === $sources ) {
			$default_sources = array(
				'code-snippets' => new Rf_Site_Functionality_Code_Snippets_Source(),
			);
			if ( function_exists( 'apply_filters' ) ) {
				/**
				 * Filters the registered migration source adapters.
				 *
				 * @since 2.3.0
				 *
				 * @param array<string, Rf_Site_Functionality_Migration_Source> $sources Adapters keyed by slug.
				 */
				$sources = apply_filters( 'rf_site_functionality_migration_sources', $default_sources );
			} else {
				$sources = $default_sources;
			}
		}
		if ( is_array( $sources ) ) {
			foreach ( $sources as $adapter ) {
				if ( $adapter instanceof Rf_Site_Functionality_Migration_Source ) {
					$this->sources[ $adapter->get_slug() ] = $adapter;
				}
			}
		}
	}

	/**
	 * Look up a registered migration source adapter by slug.
	 *
	 * @since 2.3.0
	 * @param string $slug Source slug.
	 * @return Rf_Site_Functionality_Migration_Source|WP_Error
	 */
	public function get_source( $slug ) {
		$slug = is_string( $slug ) ? trim( $slug ) : '';
		if ( '' === $slug ) {
			$slug = 'code-snippets';
		}
		if ( isset( $this->sources[ $slug ] ) ) {
			return $this->sources[ $slug ];
		}
		return new WP_Error(
			'rf_site_functionality_unknown_migration_source',
			sprintf( 'Unknown migration source: %s.', $slug )
		);
	}

	/**
	 * Build a zero-write inspection plan for a migration source.
	 *
	 * @since 2.3.0
	 * @param string               $source_slug Source adapter slug.
	 * @param array<string, mixed> $options     Optional keys: active_only (bool), snippet_ids (int[]).
	 * @return array<string, mixed>|WP_Error
	 */
	public function inspect( $source_slug = 'code-snippets', $options = array() ) {
		$source = $this->get_source( $source_slug );
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$active_only = array_key_exists( 'active_only', $options ) ? (bool) $options['active_only'] : true;
		$snippet_ids = isset( $options['snippet_ids'] ) && is_array( $options['snippet_ids'] ) ? $options['snippet_ids'] : array();
		$available   = $source->is_available();

		$counts = array(
			'total'       => 0,
			'active'      => 0,
			'ready'       => 0,
			'blocked'     => 0,
			'unsupported' => 0,
			'conflicts'   => 0,
		);

		$plans = array();
		if ( $available ) {
			$rows    = $source->list_snippets( $active_only, $snippet_ids );
			$claimed = array();
			foreach ( $rows as $row ) {
				$plan = $this->plan_snippet( $source, $row, $claimed );
				$claimed[ $plan['target_filename'] ] = true;

				++$counts['total'];
				if ( $plan['active'] ) {
					++$counts['active'];
				}
				if ( 'migrate' === $plan['action'] ) {
					++$counts['ready'];
				} elseif ( 'skip_unsupported' === $plan['action'] ) {
					++$counts['unsupported'];
				} elseif ( 'skip_lint' === $plan['action'] ) {
					++$counts['blocked'];
				} elseif ( 'conflict' === $plan['action'] ) {
					++$counts['conflicts'];
				}

				unset( $plan['generated_content'] );
				$plans[] = $plan;
			}
		}

		return array(
			'source'    => $source->get_slug(),
			'label'     => $source->get_label(),
			'available' => $available,
			'counts'    => $counts,
			'snippets'  => $plans,
		);
	}

	/**
	 * Migrate snippets from a source adapter into the snippet store.
	 *
	 * Defaults to dry_run: true (zero writes) and stages written files as disabled
	 * unless cutover: true is explicitly requested.
	 *
	 * @since 2.3.0
	 * @param string               $source_slug Source adapter slug.
	 * @param array<string, mixed> $options     Options: active_only, snippet_ids, dry_run, on_conflict, cutover.
	 * @param callable|null        $on_changed  Optional callback invoked with ($filename) on each file write/enable.
	 * @return array<string, mixed>|WP_Error
	 */
	public function migrate( $source_slug = 'code-snippets', $options = array(), $on_changed = null ) {
		$source = $this->get_source( $source_slug );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( ! $source->is_available() ) {
			return new WP_Error(
				'rf_site_functionality_migration_source_unavailable',
				sprintf( 'Migration source "%s" is not available on this site.', $source->get_slug() )
			);
		}

		$active_only = array_key_exists( 'active_only', $options ) ? (bool) $options['active_only'] : true;
		$snippet_ids = isset( $options['snippet_ids'] ) && is_array( $options['snippet_ids'] ) ? $options['snippet_ids'] : array();
		$dry_run     = array_key_exists( 'dry_run', $options ) ? (bool) $options['dry_run'] : true;
		$on_conflict = isset( $options['on_conflict'] ) ? (string) $options['on_conflict'] : 'skip';
		$cutover     = array_key_exists( 'cutover', $options ) ? (bool) $options['cutover'] : false;

		if ( ! in_array( $on_conflict, array( 'skip', 'rename', 'overwrite' ), true ) ) {
			return new WP_Error(
				'rf_site_functionality_invalid_conflict_policy',
				'on_conflict must be one of: skip, rename, overwrite.'
			);
		}

		$rows    = $source->list_snippets( $active_only, $snippet_ids );
		$claimed = array();
		$results = array();
		$summary = array(
			'total'              => 0,
			'migrated'           => 0,
			'enabled'            => 0,
			'source_deactivated' => 0,
			'skipped'            => 0,
			'errors'             => 0,
		);

		foreach ( $rows as $row ) {
			++$summary['total'];
			$plan = $this->plan_snippet( $source, $row, $claimed );

			if ( 'skip_unsupported' === $plan['action'] ) {
				++$summary['skipped'];
				$results[] = $this->result_row( $plan, 'skipped_unsupported', 'none', false, 'Unsupported snippet scope.' );
				continue;
			}

			if ( 'skip_lint' === $plan['action'] ) {
				++$summary['skipped'];
				$results[] = $this->result_row( $plan, 'skipped_lint', 'none', false, $plan['lint_error'] );
				continue;
			}

			$target_filename = $plan['target_filename'];
			$write_mode      = 'create';

			if ( $plan['conflict'] ) {
				if ( 'skip' === $on_conflict ) {
					++$summary['skipped'];
					$results[] = $this->result_row( $plan, 'skipped_conflict', 'none', false, 'Target filename already exists.' );
					continue;
				}
				if ( 'rename' === $on_conflict ) {
					$target_filename         = $this->resolve_unique_filename( $target_filename, $claimed );
					$plan['target_filename'] = $target_filename;
					$write_mode              = 'create';
				} elseif ( 'overwrite' === $on_conflict ) {
					if ( 'enabled' === $plan['existing_status'] || isset( $claimed[ $target_filename ] ) ) {
						++$summary['skipped'];
						$results[] = $this->result_row(
							$plan,
							'skipped_conflict_enabled',
							'none',
							false,
							'Cannot overwrite an enabled snippet or duplicate target within the same batch.'
						);
						continue;
					}
					$write_mode = 'update';
				}
			}

			$claimed[ $target_filename ] = true;
			$should_cutover              = $cutover && $plan['active'];

			if ( $dry_run ) {
				++$summary['migrated'];
				if ( $should_cutover ) {
					++$summary['enabled'];
					++$summary['source_deactivated'];
				}
				$results[] = $this->result_row(
					$plan,
					$should_cutover ? 'would_cutover' : 'would_migrate',
					$should_cutover ? 'enabled' : 'disabled',
					$should_cutover,
					''
				);
				continue;
			}

			$written = ( 'update' === $write_mode )
				? $this->store->update( $target_filename, $plan['generated_content'] )
				: $this->store->create( $target_filename, $plan['generated_content'] );

			if ( is_wp_error( $written ) ) {
				++$summary['errors'];
				$results[] = $this->result_row( $plan, 'error', 'none', false, $written->get_error_message() );
				continue;
			}

			if ( is_callable( $on_changed ) ) {
				call_user_func( $on_changed, $written['filename'] );
			}

			if ( $should_cutover ) {
				// Atomic cutover order: deactivate source row BEFORE enabling the migrated file
				// so both plugins never declare the same function simultaneously.
				if ( ! $source->deactivate_snippet( $plan['source_id'] ) ) {
					++$summary['migrated'];
					++$summary['errors'];
					$results[] = $this->result_row(
						$plan,
						'migrated_cutover_failed',
						'disabled',
						false,
						'Could not deactivate source snippet; migrated file was left disabled to avoid duplicate execution.'
					);
					continue;
				}
				++$summary['source_deactivated'];

				if ( ! $this->store->enable( $written['filename'] ) ) {
					++$summary['migrated'];
					++$summary['errors'];
					$results[] = $this->result_row(
						$plan,
						'migrated_enable_failed',
						'disabled',
						true,
						'Source snippet was deactivated, but the migrated file could not be enabled.'
					);
					continue;
				}

				if ( is_callable( $on_changed ) ) {
					call_user_func( $on_changed, $written['filename'] );
				}

				++$summary['migrated'];
				++$summary['enabled'];
				$results[] = $this->result_row( $plan, 'migrated_and_enabled', 'enabled', true, '' );
				continue;
			}

			++$summary['migrated'];
			$results[] = $this->result_row( $plan, 'migrated_disabled', 'disabled', false, '' );
		}

		return array(
			'source'      => $source->get_slug(),
			'dry_run'     => $dry_run,
			'cutover'     => $cutover,
			'on_conflict' => $on_conflict,
			'summary'     => $summary,
			'results'     => $results,
		);
	}

	/**
	 * Build a migration plan for one source snippet without touching disk or DB.
	 *
	 * @param Rf_Site_Functionality_Migration_Source $source  Source adapter.
	 * @param array<string, mixed>                   $row     Normalized source snippet record.
	 * @param array<string, bool>                    $claimed Filenames already claimed earlier in this batch.
	 * @return array<string, mixed>
	 */
	private function plan_snippet( Rf_Site_Functionality_Migration_Source $source, $row, $claimed ) {
		$id          = isset( $row['id'] ) ? (int) $row['id'] : 0;
		$name        = isset( $row['name'] ) ? (string) $row['name'] : '';
		$scope       = isset( $row['scope'] ) ? (string) $row['scope'] : 'global';
		$active      = ! empty( $row['active'] );
		$priority    = $this->clamp_priority( isset( $row['priority'] ) ? $row['priority'] : 10 );
		$tags        = $this->clean_header_value( isset( $row['tags'] ) ? (string) $row['tags'] : '' );
		$mapped      = $source->map_scope( $scope );
		$warnings    = $mapped['warnings'];
		$filename    = $this->slugify_filename( $name, $id );
		$existing    = $this->existing_status( $filename );
		$batch_dup   = isset( $claimed[ $filename ] );
		$conflict    = ( '' !== $existing ) || $batch_dup;

		if ( $batch_dup ) {
			$warnings[] = 'duplicate_target_filename';
		}

		$mapped_header = array(
			'run_context' => (string) $mapped['run_context'],
			'priority'    => $priority,
			'type'        => (string) $mapped['type'],
			'hook'        => (string) $mapped['hook'],
			'tags'        => $tags,
		);

		$generated          = '';
		$lint_status        = 'skipped';
		$lint_error         = '';
		$declared_functions = array();
		$action             = 'skip_unsupported';

		if ( $mapped['supported'] ) {
			$generated = $this->build_source( $source->get_slug(), $row, $mapped_header );
			if ( strlen( $generated ) > Rf_Site_Functionality_Snippet_Store::MAX_SOURCE_BYTES ) {
				$lint_status = 'fail';
				$lint_error  = 'Snippet content must be 256 KB or smaller.';
				$action      = 'skip_lint';
			} else {
				$lint = Rf_Site_Functionality_Php_Lint::check( $generated );
				if ( is_wp_error( $lint ) ) {
					$lint_status = 'fail';
					$lint_error  = $lint->get_error_message();
					$action      = 'skip_lint';
				} else {
					$lint_status        = 'pass';
					$declared_functions = self::detect_unguarded_functions( $generated );
					if ( ! empty( $declared_functions ) ) {
						$warnings[] = 'declares_named_functions';
					}
					$action = $conflict ? 'conflict' : 'migrate';
				}
			}
		}

		return array(
			'source_id'          => $id,
			'name'               => $name,
			'active'             => $active,
			'source_scope'       => $scope,
			'target_filename'    => $filename,
			'conflict'           => $conflict,
			'existing_status'    => $existing,
			'mapped_header'      => $mapped_header,
			'lint_status'        => $lint_status,
			'lint_error'         => $lint_error,
			'warnings'           => array_values( array_unique( $warnings ) ),
			'declared_functions' => $declared_functions,
			'action'             => $action,
			'generated_content'  => $generated,
		);
	}

	/**
	 * Build a single result row for migrate().
	 *
	 * @param array<string, mixed> $plan               Snippet plan.
	 * @param string               $outcome            Outcome code.
	 * @param string               $status             Resulting file status (none|disabled|enabled).
	 * @param bool                 $source_deactivated Whether source row was deactivated.
	 * @param string               $error              Error/skip detail if any.
	 * @return array<string, mixed>
	 */
	private function result_row( $plan, $outcome, $status, $source_deactivated, $error ) {
		return array(
			'source_id'          => (int) $plan['source_id'],
			'name'               => (string) $plan['name'],
			'target_filename'    => (string) $plan['target_filename'],
			'outcome'            => $outcome,
			'status'             => $status,
			'source_deactivated' => (bool) $source_deactivated,
			'warnings'           => $plan['warnings'],
			'error'              => (string) $error,
		);
	}

	/**
	 * Generate a Site Functionality PHP file with direct-access guard and docblock header.
	 *
	 * @param string               $source_slug   Migration source slug.
	 * @param array<string, mixed> $row           Normalized source snippet record.
	 * @param array<string, mixed> $mapped_header Mapped header values.
	 * @return string
	 */
	public function build_source( $source_slug, $row, $mapped_header ) {
		$id          = isset( $row['id'] ) ? (int) $row['id'] : 0;
		$title       = $this->clean_header_value( isset( $row['name'] ) ? (string) $row['name'] : '' );
		$description = $this->clean_header_value( isset( $row['description'] ) ? ( function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( (string) $row['description'] ) : strip_tags( (string) $row['description'] ) ) : '' );
		$code        = isset( $row['code'] ) ? (string) $row['code'] : '';
		$type        = isset( $mapped_header['type'] ) ? (string) $mapped_header['type'] : 'php';

		$lines   = array();
		$lines[] = '<?php';
		$lines[] = "if ( ! defined( 'ABSPATH' ) ) {";
		$lines[] = "\texit;";
		$lines[] = '}';
		$lines[] = '/**';
		if ( '' !== $title ) {
			$lines[] = ' * Title: ' . $title;
		}
		if ( '' !== $description ) {
			$lines[] = ' * Description: ' . $description;
		}
		$lines[] = ' * Run-Context: ' . $mapped_header['run_context'];
		$lines[] = ' * Priority: ' . (int) $mapped_header['priority'];
		if ( '' !== $type && 'php' !== $type ) {
			$lines[] = ' * Type: ' . $type;
		}
		if ( ! empty( $mapped_header['hook'] ) ) {
			$lines[] = ' * Hook: ' . $mapped_header['hook'];
		}
		if ( ! empty( $mapped_header['tags'] ) ) {
			$lines[] = ' * Tags: ' . $mapped_header['tags'];
		}
		$lines[] = ' * Migrated-From: ' . $this->clean_header_value( $source_slug ) . ' #' . $id;
		$lines[] = ' */';

		$header = implode( "\n", $lines );
		$body   = str_replace( array( "\r\n", "\r" ), "\n", $code );

		if ( 'content' === $type ) {
			return $header . "\n?>\n" . ltrim( $body, "\n" ) . "\n";
		}

		// Strip leading opening tag when a DB snippet already includes one.
		$trimmed = ltrim( $body );
		if ( 0 === strpos( $trimmed, '<?php' ) ) {
			$body = ltrim( substr( $trimmed, 5 ), " \t\n" );
		} else {
			$body = ltrim( $body, "\n" );
		}

		return $header . "\n\n" . rtrim( $body ) . "\n";
	}

	/**
	 * Detect top-level named PHP function declarations that are not guarded with function_exists().
	 *
	 * Used to warn callers that enabling the migrated snippet while the source plugin's copy
	 * is still active would trigger a PHP `Cannot redeclare` fatal error.
	 *
	 * @since 2.3.0
	 * @param string $php_code PHP source code.
	 * @return string[] Unguarded top-level function names.
	 */
	public static function detect_unguarded_functions( $php_code ) {
		if ( ! is_string( $php_code ) || '' === trim( $php_code ) ) {
			return array();
		}
		$code = trim( $php_code );
		if ( 0 !== strpos( $code, '<?php' ) ) {
			$code = "<?php\n" . $php_code;
		}
		try {
			$tokens = token_get_all( $code, TOKEN_PARSE );
		} catch ( ParseError $error ) {
			return array();
		}

		// Collect all function names referenced in function_exists('name') calls.
		$guarded = array();
		$count   = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$tok = $tokens[ $i ];
			if ( ! is_array( $tok ) || T_STRING !== $tok[0] || 'function_exists' !== strtolower( $tok[1] ) ) {
				continue;
			}
			$next_idx = self::next_significant_index( $tokens, $i + 1 );
			if ( null === $next_idx || '(' !== $tokens[ $next_idx ] ) {
				continue;
			}
			$arg_idx = self::next_significant_index( $tokens, $next_idx + 1 );
			if ( null === $arg_idx || ! is_array( $tokens[ $arg_idx ] ) || T_CONSTANT_ENCAPSED_STRING !== $tokens[ $arg_idx ][0] ) {
				continue;
			}
			$lit = trim( (string) $tokens[ $arg_idx ][1], '\'"' );
			if ( '' !== $lit ) {
				$guarded[ strtolower( ltrim( $lit, '\\' ) ) ] = true;
			}
		}

		// Track class/interface/trait/enum bodies so methods are not mistaken for global functions.
		$type_tokens = array( T_CLASS, T_INTERFACE, T_TRAIT );
		if ( defined( 'T_ENUM' ) ) {
			$type_tokens[] = T_ENUM;
		}

		$declared        = array();
		$brace_depth     = 0;
		$type_depth      = null;
		$expect_type_blk = false;

		for ( $i = 0; $i < $count; $i++ ) {
			$tok = $tokens[ $i ];
			if ( '{' === $tok || ( is_array( $tok ) && in_array( $tok[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$brace_depth;
				if ( $expect_type_blk && null === $type_depth ) {
					$type_depth      = $brace_depth;
					$expect_type_blk = false;
				}
				continue;
			}
			if ( '}' === $tok ) {
				if ( null !== $type_depth && $brace_depth === $type_depth ) {
					$type_depth = null;
				}
				$brace_depth = max( 0, $brace_depth - 1 );
				continue;
			}
			if ( ! is_array( $tok ) ) {
				continue;
			}
			if ( in_array( $tok[0], $type_tokens, true ) ) {
				$prev_idx = self::prev_significant_index( $tokens, $i - 1 );
				$is_class_const = null !== $prev_idx && is_array( $tokens[ $prev_idx ] ) && T_DOUBLE_COLON === $tokens[ $prev_idx ][0];
				if ( ! $is_class_const ) {
					$expect_type_blk = true;
				}
				continue;
			}
			if ( T_FUNCTION !== $tok[0] || null !== $type_depth ) {
				continue;
			}
			$name_idx = self::next_significant_index( $tokens, $i + 1 );
			if ( null !== $name_idx && '&' === $tokens[ $name_idx ] ) {
				$name_idx = self::next_significant_index( $tokens, $name_idx + 1 );
			}
			if ( null === $name_idx || ! is_array( $tokens[ $name_idx ] ) || T_STRING !== $tokens[ $name_idx ][0] ) {
				continue;
			}
			$fn_name = (string) $tokens[ $name_idx ][1];
			if ( ! isset( $guarded[ strtolower( $fn_name ) ] ) ) {
				$declared[] = $fn_name;
			}
		}

		return array_values( array_unique( $declared ) );
	}

	/**
	 * Convert a snippet title into a safe `.php` filename.
	 *
	 * @since 2.3.0
	 * @param string $name Snippet title.
	 * @param int    $id   Fallback numeric ID.
	 * @return string
	 */
	public function slugify_filename( $name, $id ) {
		$slug = strtolower( trim( (string) $name ) );
		$slug = preg_replace( '/[^a-z0-9]+/', '-', $slug );
		$slug = trim( (string) $slug, '-' );
		if ( strlen( $slug ) > 64 ) {
			$slug = rtrim( substr( $slug, 0, 64 ), '-' );
		}
		if ( '' === $slug ) {
			$slug = 'snippet-' . max( 0, (int) $id );
		}
		$candidate = $slug . '.php';
		if ( in_array( $candidate, Rf_Site_Functionality_Snippet_Store::INTERNAL_FILES, true ) || ! $this->store->is_safe_filename( $candidate ) ) {
			$candidate = 'snippet-' . $slug . '.php';
		}
		return $candidate;
	}

	/**
	 * Clamp priority to the 1..100 range supported by Site Functionality.
	 *
	 * @param mixed $priority Raw priority value.
	 * @return int
	 */
	private function clamp_priority( $priority ) {
		$value = is_numeric( $priority ) ? (int) $priority : 10;
		if ( $value < 1 ) {
			return 1;
		}
		if ( $value > 100 ) {
			return 100;
		}
		return $value;
	}

	/**
	 * Strip docblock closers and collapse newlines for single-line header values.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function clean_header_value( $value ) {
		$clean = str_replace( array( '*/', "\r\n", "\r", "\n" ), array( '* /', ' ', ' ', ' ' ), (string) $value );
		$clean = preg_replace( '/\s+/', ' ', $clean );
		return trim( (string) $clean );
	}

	/**
	 * Existing on-disk status for a target filename: 'enabled', 'disabled', or ''.
	 *
	 * @param string $filename Logical basename.
	 * @return string
	 */
	private function existing_status( $filename ) {
		$paths = $this->store->file_paths( $filename );
		if ( is_wp_error( $paths ) ) {
			return '';
		}
		if ( is_file( $paths['enabled'] ) ) {
			return 'enabled';
		}
		if ( is_file( $paths['disabled'] ) ) {
			return 'disabled';
		}
		return '';
	}

	/**
	 * Pick a collision-free filename by appending -2, -3, etc.
	 *
	 * @param string              $filename Base filename ending in .php.
	 * @param array<string, bool> $claimed  Filenames already claimed in the current batch.
	 * @return string
	 */
	private function resolve_unique_filename( $filename, $claimed ) {
		$stem = '.php' === substr( $filename, -4 ) ? substr( $filename, 0, -4 ) : $filename;
		for ( $n = 2; $n <= 999; $n++ ) {
			$candidate = $stem . '-' . $n . '.php';
			if ( ! isset( $claimed[ $candidate ] ) && '' === $this->existing_status( $candidate ) ) {
				return $candidate;
			}
		}
		return $stem . '-' . uniqid() . '.php';
	}

	/**
	 * Next non-whitespace, non-comment token index.
	 *
	 * @param array<int, array<int, mixed>|string> $tokens Token list.
	 * @param int                                  $start  Start index.
	 * @return int|null
	 */
	private static function next_significant_index( $tokens, $start ) {
		$count = count( $tokens );
		for ( $i = $start; $i < $count; $i++ ) {
			$tok = $tokens[ $i ];
			if ( is_array( $tok ) && in_array( $tok[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $i;
		}
		return null;
	}

	/**
	 * Previous non-whitespace, non-comment token index.
	 *
	 * @param array<int, array<int, mixed>|string> $tokens Token list.
	 * @param int                                  $start  Start index.
	 * @return int|null
	 */
	private static function prev_significant_index( $tokens, $start ) {
		for ( $i = $start; $i >= 0; $i-- ) {
			$tok = $tokens[ $i ];
			if ( is_array( $tok ) && in_array( $tok[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $i;
		}
		return null;
	}
}
