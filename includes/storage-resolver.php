<?php
/**
 * Automatic snippet storage directory resolution.
 *
 * @package    Rf_Site_Functionality
 * @subpackage Rf_Site_Functionality/includes
 */

/**
 * Whether $path is inside open_basedir. An empty restriction allows every path.
 *
 * @param string $path    Absolute path.
 * @param string $basedir open_basedir value.
 * @return bool
 */
function rf_site_functionality_path_allowed( $path, $basedir ) {
	if ( ! is_string( $basedir ) || '' === $basedir ) {
		return true;
	}
	$path = strtolower( str_replace( '\\', '/', $path ) );
	foreach ( explode( PATH_SEPARATOR, $basedir ) as $allowed ) {
		$allowed = strtolower( rtrim( str_replace( '\\', '/', $allowed ), '/' ) );
		if ( '' !== $allowed && ( $path === $allowed || 0 === strpos( $path, $allowed . '/' ) ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Folder name for this site's private snippet directory.
 *
 * The hash keeps two sites on the same machine from sharing one folder.
 *
 * @param string|null $abspath Optional WordPress root path.
 * @return string
 */
function rf_site_functionality_snippet_folder_name( $abspath = null ) {
	$raw  = null === $abspath ? ABSPATH : (string) $abspath;
	$root = strtolower( rtrim( str_replace( '\\', '/', $raw ), '/' ) );
	return 'mc-snippets-' . substr( md5( $root ), 0, 12 );
}

/**
 * Preferred snippet directory, next to WordPress and outside the web root.
 *
 * Preserves the filesystem case of ABSPATH so case-sensitive hosts resolve the
 * real parent directory.
 *
 * @param string|null $abspath Optional WordPress root path.
 * @return string
 */
function rf_site_functionality_sibling_snippets_dir( $abspath = null ) {
	$raw  = null === $abspath ? ABSPATH : (string) $abspath;
	$root = rtrim( str_replace( '\\', '/', $raw ), '/' );
	return dirname( str_replace( '/', DIRECTORY_SEPARATOR, $root ) ) . DIRECTORY_SEPARATOR . rf_site_functionality_snippet_folder_name( $raw );
}

/**
 * Host-provided private_html sibling snippet directory, outside the web root.
 *
 * Managed hosts such as Cloudways keep dirname(ABSPATH) root-owned while
 * providing a writable sibling private_html directory next to public_html.
 *
 * @since 2.3.0
 * @param string|null $abspath Optional WordPress root path.
 * @return string
 */
function rf_site_functionality_private_html_snippets_dir( $abspath = null ) {
	$raw  = null === $abspath ? ABSPATH : (string) $abspath;
	$root = rtrim( str_replace( '\\', '/', $raw ), '/' );
	return dirname( str_replace( '/', DIRECTORY_SEPARATOR, $root ) )
		. DIRECTORY_SEPARATOR . 'private_html'
		. DIRECTORY_SEPARATOR . rf_site_functionality_snippet_folder_name( $raw );
}

/**
 * Base folder for the automatic in-web-root fallback (wp-content/rf-snippets).
 *
 * @param string|null $wp_content_dir Optional wp-content path.
 * @return string
 */
function rf_site_functionality_wp_content_snippets_base_dir( $wp_content_dir = null ) {
	$content = null === $wp_content_dir ? WP_CONTENT_DIR : (string) $wp_content_dir;
	return rtrim( $content, '/\\' ) . DIRECTORY_SEPARATOR . 'rf-snippets';
}

/**
 * Find an existing 128-bit hex subfolder inside wp-content/rf-snippets or generate a new one.
 *
 * @param string $base_dir Base wp-content/rf-snippets directory.
 * @return string
 */
function rf_site_functionality_wp_content_snippets_subdir( $base_dir ) {
	$base_dir = rtrim( (string) $base_dir, '/\\' );
	if ( is_dir( $base_dir ) ) {
		$entries = scandir( $base_dir );
		if ( is_array( $entries ) ) {
			sort( $entries );
			foreach ( $entries as $entry ) {
				if ( 1 === preg_match( '/^[a-f0-9]{32}$/', $entry ) && is_dir( $base_dir . DIRECTORY_SEPARATOR . $entry ) ) {
					return $base_dir . DIRECTORY_SEPARATOR . $entry;
				}
			}
		}
	}
	return $base_dir . DIRECTORY_SEPARATOR . bin2hex( random_bytes( 16 ) );
}

/**
 * Automatic in-web-root fallback directory, inside a random 128-bit subfolder.
 *
 * @param string|null $wp_content_dir Optional wp-content path.
 * @return string
 */
function rf_site_functionality_wp_content_snippets_dir( $wp_content_dir = null ) {
	$base = rf_site_functionality_wp_content_snippets_base_dir( $wp_content_dir );
	return rf_site_functionality_wp_content_snippets_subdir( $base );
}

/**
 * Move any flat files from wp-content/rf-snippets/ (2.1.0 layout) into the random subfolder.
 *
 * Leaves lockdown files (index.php, .htaccess, web.config) in the base directory.
 *
 * @param string $base_dir Base wp-content/rf-snippets directory.
 * @param string $sub_dir  Random 128-bit subfolder.
 * @return void
 */
function rf_site_functionality_migrate_flat_fallback( $base_dir, $sub_dir ) {
	if ( ! is_dir( $base_dir ) || ! is_dir( $sub_dir ) ) {
		return;
	}
	$entries = scandir( $base_dir );
	if ( ! is_array( $entries ) ) {
		return;
	}
	$keep = array( '.', '..', 'index.php', '.htaccess', 'web.config' );
	foreach ( $entries as $entry ) {
		if ( in_array( $entry, $keep, true ) ) {
			continue;
		}
		$src = $base_dir . DIRECTORY_SEPARATOR . $entry;
		if ( ! is_file( $src ) ) {
			continue;
		}
		$dst = $sub_dir . DIRECTORY_SEPARATOR . $entry;
		if ( ! is_file( $dst ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@rename( $src, $dst );
		}
	}
}

/**
 * Copy snippet and state files from a single fallback directory into an outside-web-root store.
 *
 * Leaves lockdown/probe files behind in the source directory (removing them only once
 * every real snippet/state file has been verified in $dest).
 *
 * @since 2.3.0
 * @param string $source Fallback directory (either wp-content/rf-snippets or a 32-hex subfolder).
 * @param string $dest   Writable outside-web-root destination directory.
 * @return bool True when all snippet/state files were adopted (or none existed); false on conflict or copy error.
 */
function rf_site_functionality_adopt_fallback_dir( $source, $dest ) {
	$source = rtrim( (string) $source, '/\\' );
	$dest   = rtrim( (string) $dest, '/\\' );
	if ( '' === $source || ! is_dir( $source ) || ! is_dir( $dest ) ) {
		return true;
	}
	$source_real = realpath( $source );
	$dest_real   = realpath( $dest );
	if ( false !== $source_real && false !== $dest_real && $source_real === $dest_real ) {
		return true;
	}

	$entries = scandir( $source );
	if ( ! is_array( $entries ) ) {
		return false;
	}

	$lockdown   = array( 'index.php', '.htaccess', 'web.config', 'rf-lockdown-probe.php' );
	$real_files = array();

	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry || in_array( $entry, $lockdown, true ) ) {
			continue;
		}
		$src = $source . DIRECTORY_SEPARATOR . $entry;
		if ( ! is_file( $src ) ) {
			continue;
		}
		$real_files[] = $entry;
	}

	foreach ( $real_files as $entry ) {
		$src    = $source . DIRECTORY_SEPARATOR . $entry;
		$target = $dest . DIRECTORY_SEPARATOR . $entry;

		if ( is_file( $target ) ) {
			if ( filesize( $target ) === filesize( $src ) ) {
				continue;
			}
			return false;
		}
		if ( ! copy( $src, $target ) || ! is_file( $target ) || filesize( $target ) !== filesize( $src ) ) {
			if ( is_file( $target ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@unlink( $target );
			}
			return false;
		}
		require_once __DIR__ . '/class-rf-site-functionality-snippet-store.php';
		Rf_Site_Functionality_Snippet_Store::sync_file_perms( $target );
	}

	foreach ( $real_files as $entry ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@unlink( $source . DIRECTORY_SEPARATOR . $entry );
	}
	foreach ( $lockdown as $entry ) {
		$path = $source . DIRECTORY_SEPARATOR . $entry;
		if ( is_file( $path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $path );
		}
	}

	$left = scandir( $source );
	if ( is_array( $left ) && 2 === count( $left ) ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@rmdir( $source );
	}

	return true;
}

/**
 * Safely adopt existing snippets from wp-content/rf-snippets/ (both 2.1.0 flat and 2.2.0 32-hex layouts)
 * into an outside-web-root snippet directory.
 *
 * @since 2.3.0
 * @param string $fallback_base Base wp-content/rf-snippets directory.
 * @param string $dest          Writable outside-web-root destination directory.
 * @param string $basedir       open_basedir value.
 * @return bool True when adoption succeeded (or no fallback existed); false when a file could not be adopted safely.
 */
function rf_site_functionality_adopt_wp_content_fallback( $fallback_base, $dest, $basedir ) {
	if ( ! rf_site_functionality_path_allowed( $fallback_base, $basedir ) || ! is_dir( $fallback_base ) ) {
		return true;
	}

	$entries = scandir( $fallback_base );
	if ( ! is_array( $entries ) ) {
		return false;
	}

	sort( $entries );
	foreach ( $entries as $entry ) {
		if ( 1 === preg_match( '/^[a-f0-9]{32}$/', $entry ) ) {
			$sub = $fallback_base . DIRECTORY_SEPARATOR . $entry;
			if ( is_dir( $sub ) && ! rf_site_functionality_adopt_fallback_dir( $sub, $dest ) ) {
				return false;
			}
		}
	}

	return rf_site_functionality_adopt_fallback_dir( $fallback_base, $dest );
}

/**
 * Legacy temp fallback path used by 1.2.1–2.0.0 when open_basedir blocked the sibling.
 *
 * @param string|null $abspath  Optional WordPress root path.
 * @param string|null $temp_dir Optional temp directory.
 * @return string
 */
function rf_site_functionality_temp_snippets_dir( $abspath = null, $temp_dir = null ) {
	$base = null === $temp_dir ? sys_get_temp_dir() : (string) $temp_dir;
	return rtrim( $base, '/\\' ) . DIRECTORY_SEPARATOR . rf_site_functionality_snippet_folder_name( $abspath );
}

/**
 * Whether $path is located inside $parent_dir.
 *
 * @param string $path       Candidate path.
 * @param string $parent_dir Directory to test against.
 * @return bool
 */
function rf_site_functionality_path_is_inside_dir( $path, $parent_dir ) {
	$path_real   = realpath( $path );
	$parent_real = realpath( $parent_dir );
	$norm_path   = rtrim( str_replace( '\\', '/', false !== $path_real ? $path_real : $path ), '/' );
	$norm_parent = rtrim( str_replace( '\\', '/', false !== $parent_real ? $parent_real : $parent_dir ), '/' );
	if ( '' === $norm_path || '' === $norm_parent ) {
		return false;
	}
	if ( DIRECTORY_SEPARATOR === '\\' ) {
		$norm_path   = strtolower( $norm_path );
		$norm_parent = strtolower( $norm_parent );
	}
	return $norm_path === $norm_parent || 0 === strpos( $norm_path, $norm_parent . '/' );
}

/**
 * Test whether a candidate snippet directory is allowed and writable (creating it if needed).
 *
 * Preserves group-writability (0775) when the parent directory is group-writable, so
 * SSH/WP-CLI users sharing the web-server group on hosts like Cloudways can also write.
 *
 * @param string $dir     Candidate directory path.
 * @param string $basedir open_basedir value.
 * @return array{ok: bool, reason: string, dir: string}
 */
function rf_site_functionality_can_use_dir( $dir, $basedir ) {
	if ( ! rf_site_functionality_path_allowed( $dir, $basedir ) ) {
		return array(
			'ok'     => false,
			'reason' => 'open_basedir',
			'dir'    => $dir,
		);
	}
	if ( is_dir( $dir ) ) {
		if ( is_writable( $dir ) ) {
			$real = realpath( $dir );
			return array(
				'ok'     => true,
				'reason' => '',
				'dir'    => ( is_string( $real ) && '' !== $real ) ? $real : $dir,
			);
		}
		return array(
			'ok'     => false,
			'reason' => 'dir_not_writable',
			'dir'    => $dir,
		);
	}
	$parent = dirname( $dir );
	if ( ! is_dir( $parent ) || ! is_writable( $parent ) ) {
		return array(
			'ok'     => false,
			'reason' => 'parent_not_writable',
			'dir'    => $dir,
		);
	}

	$mode = 0755;
	if ( '/' === DIRECTORY_SEPARATOR && function_exists( 'fileperms' ) ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$parent_perms = @fileperms( $parent );
		if ( false !== $parent_perms && 0 !== ( $parent_perms & 0020 ) ) {
			$mode = 0775;
		}
	}

	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( @mkdir( $dir, $mode, true ) && is_dir( $dir ) && is_writable( $dir ) ) {
		if ( 0775 === $mode && function_exists( 'chmod' ) && function_exists( 'fileperms' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$actual_perms = @fileperms( $dir );
			if ( false !== $actual_perms && 0 === ( $actual_perms & 0020 ) ) {
				// Preserve umask for world bits while restoring group-write to match parent.
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@chmod( $dir, ( $actual_perms & 0777 ) | 0020 );
			}
		}
		$real = realpath( $dir );
		return array(
			'ok'     => true,
			'reason' => '',
			'dir'    => ( is_string( $real ) && '' !== $real ) ? $real : $dir,
		);
	}
	return array(
		'ok'     => false,
		'reason' => 'mkdir_failed',
		'dir'    => $dir,
	);
}

/**
 * Resolve the best writable snippet storage directory and record how it was chosen.
 *
 * Order:
 * 1. Explicit RF_SITE_FUNCTIONALITY_SNIPPETS_DIR constant (if defined in wp-config.php).
 * 2. Private sibling outside ABSPATH, when allowed by open_basedir and writable.
 * 3. Host-provided private_html sibling outside ABSPATH, when it already exists and is writable.
 * 4. Locked-down wp-content/rf-snippets/<32-hex>/, when outside-web-root storage cannot be used.
 *
 * @param array<string, string> $options Optional overrides for tests.
 * @return array{dir: string, tier: string, fallback_reason: string, inside_web_root: bool, writable: bool}
 */
function rf_site_functionality_resolve_storage( $options = array() ) {
	$abspath        = isset( $options['abspath'] ) ? (string) $options['abspath'] : ABSPATH;
	$wp_content_dir = isset( $options['wp_content_dir'] ) ? (string) $options['wp_content_dir'] : WP_CONTENT_DIR;
	$basedir        = isset( $options['open_basedir'] ) ? (string) $options['open_basedir'] : (string) ini_get( 'open_basedir' );
	$temp_dir       = isset( $options['temp_dir'] ) ? (string) $options['temp_dir'] : sys_get_temp_dir();
	$custom_dir     = isset( $options['custom_dir'] ) ? trim( (string) $options['custom_dir'] ) : '';

	if ( '' !== $custom_dir ) {
		$custom_dir = rtrim( $custom_dir, '/\\' );
		$inside     = rf_site_functionality_path_is_inside_dir( $custom_dir, $abspath )
			|| rf_site_functionality_path_is_inside_dir( $custom_dir, $wp_content_dir );
		$writable   = ( is_dir( $custom_dir ) && is_writable( $custom_dir ) )
			|| ( ! is_dir( $custom_dir ) && is_dir( dirname( $custom_dir ) ) && is_writable( dirname( $custom_dir ) ) );
		return array(
			'dir'             => $custom_dir,
			'tier'            => 'custom',
			'fallback_reason' => '',
			'inside_web_root' => $inside,
			'writable'        => $writable,
		);
	}

	$sibling       = rf_site_functionality_sibling_snippets_dir( $abspath );
	$private_html  = rf_site_functionality_private_html_snippets_dir( $abspath );
	$fallback_base = rf_site_functionality_wp_content_snippets_base_dir( $wp_content_dir );
	$temp          = rf_site_functionality_temp_snippets_dir( $abspath, $temp_dir );

	$sibling_check = rf_site_functionality_can_use_dir( $sibling, $basedir );
	if ( $sibling_check['ok'] ) {
		if ( is_dir( $temp ) && rf_site_functionality_path_allowed( $temp, $basedir ) ) {
			require_once __DIR__ . '/class-rf-site-functionality-snippet-migration.php';
			Rf_Site_Functionality_Snippet_Migration::adopt_store( $temp, $sibling_check['dir'] );
		}
		rf_site_functionality_adopt_wp_content_fallback( $fallback_base, $sibling_check['dir'], $basedir );
		return array(
			'dir'             => $sibling_check['dir'],
			'tier'            => 'outside_root',
			'fallback_reason' => '',
			'inside_web_root' => false,
			'writable'        => true,
		);
	}

	$private_html_parent = dirname( $private_html );
	if (
		rf_site_functionality_path_allowed( $private_html, $basedir )
		&& (
			is_dir( $private_html )
			|| ( rf_site_functionality_path_allowed( $private_html_parent, $basedir ) && is_dir( $private_html_parent ) )
		)
	) {
		$private_html_check = rf_site_functionality_can_use_dir( $private_html, $basedir );
		if ( $private_html_check['ok'] ) {
			if ( is_dir( $temp ) && rf_site_functionality_path_allowed( $temp, $basedir ) ) {
				require_once __DIR__ . '/class-rf-site-functionality-snippet-migration.php';
				Rf_Site_Functionality_Snippet_Migration::adopt_store( $temp, $private_html_check['dir'] );
			}
			$adopted_fallback = rf_site_functionality_adopt_wp_content_fallback( $fallback_base, $private_html_check['dir'], $basedir );
			if ( $adopted_fallback ) {
				return array(
					'dir'             => $private_html_check['dir'],
					'tier'            => 'outside_root',
					'fallback_reason' => '',
					'inside_web_root' => false,
					'writable'        => true,
				);
			}
		}
	}

	$base_check = rf_site_functionality_can_use_dir( $fallback_base, $basedir );
	if ( $base_check['ok'] ) {
		require_once __DIR__ . '/class-rf-site-functionality-snippet-store.php';
		Rf_Site_Functionality_Snippet_Store::write_lockdown_files( $base_check['dir'] );
		$fallback       = rf_site_functionality_wp_content_snippets_subdir( $base_check['dir'] );
		$fallback_check = rf_site_functionality_can_use_dir( $fallback, $basedir );
		if ( $fallback_check['ok'] ) {
			Rf_Site_Functionality_Snippet_Store::write_lockdown_files( $fallback_check['dir'] );
			rf_site_functionality_migrate_flat_fallback( $base_check['dir'], $fallback_check['dir'] );
			if ( is_dir( $temp ) && rf_site_functionality_path_allowed( $temp, $basedir ) ) {
				require_once __DIR__ . '/class-rf-site-functionality-snippet-migration.php';
				Rf_Site_Functionality_Snippet_Migration::adopt_store( $temp, $fallback_check['dir'] );
			}
			return array(
				'dir'             => $fallback_check['dir'],
				'tier'            => 'wp_content',
				'fallback_reason' => $sibling_check['reason'],
				'inside_web_root' => true,
				'writable'        => true,
			);
		}
	}

	return array(
		'dir'             => $fallback_base,
		'tier'            => 'unwritable',
		'fallback_reason' => $sibling_check['reason'],
		'inside_web_root' => true,
		'writable'        => false,
	);
}

/**
 * Return the active storage resolution metadata for Settings and Site Health.
 *
 * @param array<string, mixed>|null $set Optional value to store during bootstrap.
 * @return array{dir: string, tier: string, fallback_reason: string, inside_web_root: bool, writable: bool}
 */
function rf_site_functionality_storage_info( $set = null ) {
	static $info = null;
	if ( is_array( $set ) ) {
		$info = $set;
	}
	if ( null === $info ) {
		$custom = defined( 'RF_SITE_FUNCTIONALITY_SNIPPETS_DIR' ) ? RF_SITE_FUNCTIONALITY_SNIPPETS_DIR : '';
		$info   = rf_site_functionality_resolve_storage( '' !== $custom ? array( 'custom_dir' => $custom ) : array() );
	}
	return $info;
}

/**
 * Snippet directory path resolved automatically for this host.
 *
 * Prefers a private sibling directory outside the web root (directly next to
 * WordPress or inside an existing sibling private_html directory) and falls back
 * to a locked-down wp-content/rf-snippets directory when neither is writable.
 *
 * @return string
 */
function rf_site_functionality_private_snippets_dir() {
	$resolved = rf_site_functionality_resolve_storage();
	rf_site_functionality_storage_info( $resolved );
	return $resolved['dir'];
}
