<?php
/**
 * Migration source adapter contract.
 *
 * @package    Rf_Site_Functionality
 * @subpackage Rf_Site_Functionality/includes/migrations
 */

/**
 * Contract for reading snippets from a third-party snippet plugin during migration.
 *
 * @since 2.3.0
 */
interface Rf_Site_Functionality_Migration_Source {

	/**
	 * Unique machine slug for this source (e.g. 'code-snippets').
	 *
	 * @since 2.3.0
	 * @return string
	 */
	public function get_slug();

	/**
	 * Human-readable label for this source (e.g. 'Code Snippets').
	 *
	 * @since 2.3.0
	 * @return string
	 */
	public function get_label();

	/**
	 * Whether this source's backing storage exists on the current site.
	 *
	 * @since 2.3.0
	 * @return bool
	 */
	public function is_available();

	/**
	 * Read normalized snippet records from the source.
	 *
	 * Each record contains:
	 * - id (int)
	 * - name (string)
	 * - description (string)
	 * - code (string)
	 * - scope (string)
	 * - priority (int)
	 * - active (bool)
	 * - tags (string)
	 *
	 * @since 2.3.0
	 * @param bool  $active_only Limit results to active source snippets.
	 * @param int[] $ids         Optional list of source snippet IDs to include.
	 * @return array<int, array<string, mixed>>
	 */
	public function list_snippets( $active_only = true, $ids = array() );

	/**
	 * Deactivate one source snippet row without deleting it.
	 *
	 * @since 2.3.0
	 * @param int $id Source snippet ID.
	 * @return bool True on success, false on failure.
	 */
	public function deactivate_snippet( $id );

	/**
	 * Map a source-specific scope string to Site Functionality header fields.
	 *
	 * @since 2.3.0
	 * @param string $scope Source scope identifier.
	 * @return array{run_context: string, type: string, hook: string, supported: bool, warnings: string[]}
	 */
	public function map_scope( $scope );
}
