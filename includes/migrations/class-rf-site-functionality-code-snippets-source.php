<?php
/**
 * Code Snippets migration source adapter.
 *
 * @package    Rf_Site_Functionality
 * @subpackage Rf_Site_Functionality/includes/migrations
 */

require_once __DIR__ . '/interface-rf-site-functionality-migration-source.php';

/**
 * Reads snippets from the Code Snippets plugin's `{$wpdb->prefix}snippets` table.
 *
 * Never deletes source rows; deactivation only flips `active = 0` when cutover
 * is explicitly requested.
 *
 * @since 2.3.0
 */
class Rf_Site_Functionality_Code_Snippets_Source implements Rf_Site_Functionality_Migration_Source {

	/**
	 * Database instance override (defaults to global $wpdb).
	 *
	 * @var wpdb|null
	 */
	private $db;

	/**
	 * Explicit table name override (defaults to {$wpdb->prefix}snippets).
	 *
	 * @var string|null
	 */
	private $table;

	/**
	 * @since 2.3.0
	 * @param wpdb|null   $db    Optional wpdb instance for tests.
	 * @param string|null $table Optional table name override.
	 */
	public function __construct( $db = null, $table = null ) {
		$this->db    = $db;
		$this->table = null !== $table ? (string) $table : null;
	}

	/**
	 * @since 2.3.0
	 * @return string
	 */
	public function get_slug() {
		return 'code-snippets';
	}

	/**
	 * @since 2.3.0
	 * @return string
	 */
	public function get_label() {
		return 'Code Snippets';
	}

	/**
	 * @since 2.3.0
	 * @return bool
	 */
	public function is_available() {
		$db = $this->db();
		if ( ! $db ) {
			return false;
		}
		$table = $this->table_name();
		if ( '' === $table ) {
			return false;
		}
		// Works on both MySQL/MariaDB and WordPress Studio's SQLite drop-in.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) );
		return is_string( $found ) && strtolower( $found ) === strtolower( $table );
	}

	/**
	 * @since 2.3.0
	 * @param bool  $active_only Limit results to active rows.
	 * @param int[] $ids         Optional list of snippet IDs.
	 * @return array<int, array<string, mixed>>
	 */
	public function list_snippets( $active_only = true, $ids = array() ) {
		$db = $this->db();
		if ( ! $db || ! $this->is_available() ) {
			return array();
		}
		$table = $this->table_name();
		$where = array();
		$args  = array();

		if ( $active_only ) {
			$where[] = 'active = %d';
			$args[]  = 1;
		}

		$clean_ids = array();
		if ( is_array( $ids ) ) {
			foreach ( $ids as $id ) {
				$int_id = (int) $id;
				if ( $int_id > 0 ) {
					$clean_ids[] = $int_id;
				}
			}
			$clean_ids = array_values( array_unique( $clean_ids ) );
		}

		if ( ! empty( $clean_ids ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $clean_ids ), '%d' ) );
			$where[]      = "id IN ({$placeholders})";
			$args         = array_merge( $args, $clean_ids );
		}

		// Table name is derived from $wpdb->prefix (or explicit test override) and validated as existing above.
		$sql = "SELECT id, name, description, code, tags, scope, priority, active FROM `{$table}`";
		if ( ! empty( $where ) ) {
			$sql .= ' WHERE ' . implode( ' AND ', $where );
		}
		$sql .= ' ORDER BY priority ASC, id ASC';

		if ( ! empty( $args ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$sql = $db->prepare( $sql, $args );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $rows as $row ) {
			$normalized[] = array(
				'id'          => isset( $row['id'] ) ? (int) $row['id'] : 0,
				'name'        => isset( $row['name'] ) ? (string) $row['name'] : '',
				'description' => isset( $row['description'] ) ? (string) $row['description'] : '',
				'code'        => isset( $row['code'] ) ? (string) $row['code'] : '',
				'scope'       => isset( $row['scope'] ) ? (string) $row['scope'] : 'global',
				'priority'    => isset( $row['priority'] ) ? (int) $row['priority'] : 10,
				'active'      => ! empty( $row['active'] ),
				'tags'        => isset( $row['tags'] ) ? (string) $row['tags'] : '',
			);
		}
		return $normalized;
	}

	/**
	 * @since 2.3.0
	 * @param int $id Source snippet ID.
	 * @return bool
	 */
	public function deactivate_snippet( $id ) {
		$id = (int) $id;
		$db = $this->db();
		if ( $id <= 0 || ! $db || ! $this->is_available() ) {
			return false;
		}
		$table = $this->table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $db->update(
			$table,
			array( 'active' => 0 ),
			array( 'id' => $id ),
			array( '%d' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			return false;
		}
		$this->evict_cache( $table );
		return true;
	}

	/**
	 * Invalidate Code Snippets object-cache entries for a snippets table.
	 *
	 * Code Snippets 4.x uses a version-scoped cache group (`Code_Snippets\CACHE_GROUP`,
	 * e.g. `code_snippets_4.1.0`) while older 3.x releases use `code_snippets`.
	 * Persistent Redis/Memcached drop-ins keep serving cached active rows until these
	 * entries are evicted, which can trigger duplicate-function fatals during cutover.
	 *
	 * Never calls global wp_cache_flush().
	 *
	 * @since 2.3.1
	 * @param string $table Snippets table name.
	 * @return void
	 */
	private function evict_cache( $table ) {
		if ( function_exists( '\\Code_Snippets\\clean_snippets_cache' ) ) {
			\Code_Snippets\clean_snippets_cache( $table );
		}

		$groups = array( 'code_snippets' );
		if ( defined( '\\Code_Snippets\\CACHE_GROUP' ) ) {
			$cs_group = (string) constant( '\\Code_Snippets\\CACHE_GROUP' );
			if ( '' !== $cs_group && ! in_array( $cs_group, $groups, true ) ) {
				$groups[] = $cs_group;
			}
		}

		$supports_group_flush = function_exists( 'wp_cache_flush_group' )
			&& ( ! function_exists( 'wp_cache_supports' ) || wp_cache_supports( 'flush_group' ) );

		$keys = array(
			"all_snippets_{$table}",
			"all_snippet_tags_{$table}",
			"active_snippets_global_single-use_front-end_{$table}",
			"active_snippets_global_single-use_admin_{$table}",
			"active_snippets_head-content_body-content_footer-content_{$table}",
		);

		foreach ( $groups as $group ) {
			if ( $supports_group_flush ) {
				wp_cache_flush_group( $group );
			}
			if ( function_exists( 'wp_cache_delete' ) ) {
				foreach ( $keys as $key ) {
					wp_cache_delete( $key, $group );
				}
			}
		}
	}

	/**
	 * @since 2.3.0
	 * @param string $scope Code Snippets scope string.
	 * @return array{run_context: string, type: string, hook: string, supported: bool, warnings: string[]}
	 */
	public function map_scope( $scope ) {
		$scope = strtolower( trim( (string) $scope ) );
		switch ( $scope ) {
			case 'global':
				return array(
					'run_context' => 'everywhere',
					'type'        => 'php',
					'hook'        => '',
					'supported'   => true,
					'warnings'    => array(),
				);
			case 'admin':
				return array(
					'run_context' => 'admin-only',
					'type'        => 'php',
					'hook'        => '',
					'supported'   => true,
					'warnings'    => array(),
				);
			case 'front-end':
				return array(
					'run_context' => 'frontend-only',
					'type'        => 'php',
					'hook'        => '',
					'supported'   => true,
					'warnings'    => array(),
				);
			case 'content':
				return array(
					'run_context' => 'everywhere',
					'type'        => 'content',
					'hook'        => 'shortcode',
					'supported'   => true,
					'warnings'    => array( 'shortcode_syntax_changes' ),
				);
			case 'single-use':
				return array(
					'run_context' => 'everywhere',
					'type'        => 'php',
					'hook'        => '',
					'supported'   => false,
					'warnings'    => array( 'unsupported_scope_single_use' ),
				);
			case 'site-css':
			case 'admin-css':
			case 'site-head-js':
			case 'site-footer-js':
				return array(
					'run_context' => 'everywhere',
					'type'        => 'php',
					'hook'        => '',
					'supported'   => false,
					'warnings'    => array( 'unsupported_asset_scope' ),
				);
			default:
				return array(
					'run_context' => 'everywhere',
					'type'        => 'php',
					'hook'        => '',
					'supported'   => false,
					'warnings'    => array( 'unsupported_scope' ),
				);
		}
	}

	/**
	 * Resolve the wpdb instance.
	 *
	 * @return wpdb|null
	 */
	private function db() {
		if ( null !== $this->db ) {
			return $this->db;
		}
		global $wpdb;
		return isset( $wpdb ) ? $wpdb : null;
	}

	/**
	 * Resolve the Code Snippets table name.
	 *
	 * @return string
	 */
	private function table_name() {
		if ( null !== $this->table && '' !== $this->table ) {
			return $this->table;
		}
		$db = $this->db();
		if ( ! $db || ! isset( $db->prefix ) ) {
			return '';
		}
		return $db->prefix . 'snippets';
	}
}
