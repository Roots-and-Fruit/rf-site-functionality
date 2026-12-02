<?php
/**
 * Syntax check for PHP snippets.
 *
 * @package    Rf_Site_Functionality
 * @subpackage Rf_Site_Functionality/includes
 */

/**
 * Rejects empty snippets, a short denylist of calls, and parse errors.
 *
 * @since 1.1.0
 */
class Rf_Site_Functionality_Php_Lint {

	/**
	 * @param string $php_code Snippet source.
	 * @return true|WP_Error
	 */
	public static function check( $php_code ) {
		if ( ! is_string( $php_code ) || '' === trim( $php_code ) ) {
			return new WP_Error( 'empty_content', 'Snippet content cannot be empty.' );
		}

		$code = trim( $php_code );
		if ( 0 !== strpos( $code, '<?php' ) ) {
			$code = "<?php\n" . $php_code;
		}

		try {
			$tokens = token_get_all( $code, TOKEN_PARSE );
		} catch ( ParseError $error ) {
			return new WP_Error( 'syntax_error', $error->getMessage() );
		}

		$calls = array( 'eval', 'exec', 'system', 'shell_exec', 'passthru', 'assert' );
		$count = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( '`' === $token ) {
				return new WP_Error( 'dangerous_function', 'Backtick execution is not allowed.' );
			}
			if ( ! is_array( $token ) ) {
				continue;
			}
			if ( T_EVAL === $token[0] ) {
				return self::rejected( 'eval' );
			}
			if ( in_array( $token[0], array( T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE ), true ) ) {
				if ( in_array( $token[0], array( T_INCLUDE_ONCE, T_REQUIRE_ONCE ), true ) && self::is_allowed_core_include( $tokens, $i ) ) {
					continue;
				}
				return self::rejected( strtolower( $token[1] ) );
			}
			if ( T_STRING !== $token[0] || ! in_array( strtolower( $token[1] ), $calls, true ) ) {
				continue;
			}
			$next = self::significant( $tokens, $i + 1, 1 );
			if ( '(' !== $next ) {
				continue;
			}
			$prev = self::significant( $tokens, $i - 1, -1 );
			if ( is_array( $prev ) && in_array( $prev[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON ), true ) ) {
				continue;
			}
			return self::rejected( strtolower( $token[1] ) );
		}

		return true;
	}

	/**
	 * Whether a require_once or include_once statement targets a static WordPress core include file.
	 *
	 * Allows only literal expressions terminated by `;` (with optional outer parentheses):
	 * - ABSPATH . 'wp-admin/includes/<file>.php'
	 * - ABSPATH . 'wp-includes/<file>.php'
	 * - ABSPATH . WPINC . '/<file>.php'
	 *
	 * @since 2.3.0
	 * @param array<int, array<int, mixed>|string> $tokens Token list.
	 * @param int                                   $index  Index of the T_REQUIRE_ONCE or T_INCLUDE_ONCE token.
	 * @return bool
	 */
	private static function is_allowed_core_include( $tokens, $index ) {
		$expr       = array();
		$count      = count( $tokens );
		$terminated = false;

		for ( $j = $index + 1; $j < $count; $j++ ) {
			$tok = $tokens[ $j ];
			if ( is_array( $tok ) && in_array( $tok[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			if ( ';' === $tok ) {
				$terminated = true;
				break;
			}
			$expr[] = $tok;
			if ( count( $expr ) > 7 ) {
				return false;
			}
		}

		if ( ! $terminated || empty( $expr ) ) {
			return false;
		}

		if ( '(' === $expr[0] && ')' === $expr[ count( $expr ) - 1 ] ) {
			$expr = array_slice( $expr, 1, -1 );
		}

		$len = count( $expr );
		if ( 3 === $len ) {
			if ( ! self::is_constant_token( $expr[0], 'ABSPATH' ) || '.' !== $expr[1] ) {
				return false;
			}
			$literal = self::extract_string_literal( $expr[2] );
			if ( null === $literal || false !== strpos( $literal, '..' ) ) {
				return false;
			}
			return 1 === preg_match( '#^(?:wp-admin/includes|wp-includes)/[a-zA-Z0-9_./-]+\.php$#', $literal );
		}

		if ( 5 === $len ) {
			if (
				! self::is_constant_token( $expr[0], 'ABSPATH' )
				|| '.' !== $expr[1]
				|| ! self::is_constant_token( $expr[2], 'WPINC' )
				|| '.' !== $expr[3]
			) {
				return false;
			}
			$literal = self::extract_string_literal( $expr[4] );
			if ( null === $literal || false !== strpos( $literal, '..' ) ) {
				return false;
			}
			return 1 === preg_match( '#^/[a-zA-Z0-9_./-]+\.php$#', $literal );
		}

		return false;
	}

	/**
	 * Whether a token is a bare or root-qualified reference to a named constant.
	 *
	 * @since 2.3.0
	 * @param array<int, mixed>|string $token Token.
	 * @param string                   $name  Constant name.
	 * @return bool
	 */
	private static function is_constant_token( $token, $name ) {
		if ( ! is_array( $token ) ) {
			return false;
		}
		if ( T_STRING === $token[0] && $name === $token[1] ) {
			return true;
		}
		if ( defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $token[0] && '\\' . $name === $token[1] ) {
			return true;
		}
		return false;
	}

	/**
	 * Extract the raw content of a static string literal token (no variable interpolation).
	 *
	 * @since 2.3.0
	 * @param array<int, mixed>|string $token Token.
	 * @return string|null Unquoted string, or null when not a constant string literal.
	 */
	private static function extract_string_literal( $token ) {
		if ( ! is_array( $token ) || T_CONSTANT_ENCAPSED_STRING !== $token[0] ) {
			return null;
		}
		$raw = (string) $token[1];
		if ( strlen( $raw ) < 2 ) {
			return null;
		}
		$quote = $raw[0];
		if ( ( "'" !== $quote && '"' !== $quote ) || $quote !== $raw[ strlen( $raw ) - 1 ] ) {
			return null;
		}
		return substr( $raw, 1, -1 );
	}

	/**
	 * @param string $name Call name.
	 * @return WP_Error
	 */
	private static function rejected( $name ) {
		return new WP_Error(
			'dangerous_function',
			"The use of '{$name}' is not allowed for security reasons."
		);
	}

	/**
	 * Next or previous token that is not whitespace or a comment.
	 *
	 * @param array<int, array<int, mixed>|string> $tokens Token list.
	 * @param int                                   $index  Start index.
	 * @param int                                   $step   1 or -1.
	 * @return array<int, mixed>|string|null
	 */
	private static function significant( $tokens, $index, $step ) {
		$count = count( $tokens );
		while ( $index >= 0 && $index < $count ) {
			$token = $tokens[ $index ];
			$index += $step;
			if ( ! is_array( $token ) ) {
				return $token;
			}
			if ( in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $token;
		}
		return null;
	}
}
