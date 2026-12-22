<?php
/**
 * Serialized-Safe & JSON-Safe Search & Replace Engine.
 *
 * Replaces URLs and filesystem paths across WordPress database fields without
 * corrupting PHP serialized byte lengths or instantiating serialized objects
 * (preventing PHP object injection vulnerabilities).
 *
 * @package VSA_WPM
 */

namespace VSA\WPM\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Search_Replace {

	/**
	 * Build an ordered replacement map from source manifest metadata to target site.
	 *
	 * @param array<string,string> $old Old URLs/paths ('siteurl', 'home', 'content_url', 'abspath', 'wp_content_dir').
	 * @param array<string,string> $new New URLs/paths.
	 * @return array<string,string> Map of search => replace pairs.
	 */
	public static function build_replacement_map( array $old, array $new ) {
		$pairs = array();

		$keys = array( 'content_url', 'siteurl', 'home', 'wp_content_dir', 'abspath' );
		foreach ( $keys as $key ) {
			if ( ! empty( $old[ $key ] ) && ! empty( $new[ $key ] ) && $old[ $key ] !== $new[ $key ] ) {
				$from = untrailingslashit( (string) $old[ $key ] );
				$to   = untrailingslashit( (string) $new[ $key ] );

				$pairs[ $from ] = $to;

				// Handle JSON-escaped URLs (e.g. Elementor, Gutenberg block attrs).
				$json_from = str_replace( '/', '\\/', $from );
				$json_to   = str_replace( '/', '\\/', $to );
				if ( $json_from !== $from ) {
					$pairs[ $json_from ] = $json_to;
				}

				// Handle URL-encoded variants.
				$enc_from = rawurlencode( $from );
				$enc_to   = rawurlencode( $to );
				if ( $enc_from !== $from ) {
					$pairs[ $enc_from ] = $enc_to;
				}

				// Handle scheme-relative URLs (//old-domain.com).
				if ( preg_match( '#^https?://(.+)$#i', $from, $m_from ) && preg_match( '#^https?://(.+)$#i', $to, $m_to ) ) {
					$pairs[ '//' . $m_from[1] ] = '//' . $m_to[1];
				}
			}
		}

		// Sort longest keys first so sub-paths match before root URLs.
		uksort(
			$pairs,
			function ( $a, $b ) {
				return strlen( $b ) <=> strlen( $a );
			}
		);

		return $pairs;
	}

	/**
	 * Replace all search/replace pairs inside an arbitrary string (plain or PHP-serialized).
	 *
	 * @param string               $value Raw column value.
	 * @param array<string,string> $pairs Search => replace pairs.
	 * @return string Updated value.
	 */
	public static function replace_value( $value, array $pairs ) {
		if ( ! is_string( $value ) || '' === $value || empty( $pairs ) ) {
			return $value;
		}

		// Quick bailout if no search needle appears anywhere in the raw string.
		$has_match = false;
		foreach ( $pairs as $search => $replace ) {
			if ( strpos( $value, $search ) !== false ) {
				$has_match = true;
				break;
			}
		}
		if ( ! $has_match ) {
			return $value;
		}

		if ( self::looks_serialized( $value ) ) {
			$offset = 0;
			$parsed = self::rewrite_serialized_token( $value, $offset, $pairs );
			if ( false !== $parsed && $offset === strlen( $value ) ) {
				return $parsed;
			}
		}

		return self::replace_plain( $value, $pairs );
	}

	/**
	 * Replace whole URLs and paths only: "old.com" is left alone inside "old.com.au" or "old.community".
	 *
	 * @param string               $value Text.
	 * @param array<string,string> $pairs Search => replace pairs, longest first.
	 * @return string
	 */
	private static function replace_plain( $value, array $pairs ) {
		static $cache_key = null;
		static $pattern   = '';

		$key = implode( "\n", array_keys( $pairs ) );
		if ( $key !== $cache_key ) {
			$quoted = array();
			foreach ( array_keys( $pairs ) as $search ) {
				$quoted[] = preg_quote( (string) $search, '~' );
			}
			$cache_key = $key;
			$pattern   = '~(?:' . implode( '|', $quoted ) . ')(?![A-Za-z0-9_-]|\.[A-Za-z0-9]|:[0-9])~';
		}

		$result = preg_replace_callback(
			$pattern,
			function ( $m ) use ( $pairs ) {
				return $pairs[ $m[0] ];
			},
			$value
		);

		return null === $result ? strtr( $value, $pairs ) : $result;
	}

	/**
	 * Fast check whether a string looks like a serialized PHP value.
	 *
	 * @param string $data Raw string.
	 * @return bool
	 */
	private static function looks_serialized( $data ) {
		$data = trim( $data );
		if ( strlen( $data ) < 4 ) {
			return false;
		}
		return (bool) preg_match( '/^(?:s|a|O|C|E):\d+:/', $data );
	}

	/**
	 * Pure-PHP recursive tokenizer that rewrites s:LEN:"..."; lengths in serialized
	 * payloads without ever calling unserialize() (immune to PHP object injection
	 * and preserves arbitrary plugin class names safely).
	 *
	 * @param string               $buf    Serialized buffer.
	 * @param int                  $offset Current byte cursor (passed by reference).
	 * @param array<string,string> $pairs  Replacement map.
	 * @return string|false Rewritten serialized token or false on parse mismatch.
	 */
	private static function rewrite_serialized_token( $buf, &$offset, array $pairs ) {
		$len = strlen( $buf );
		if ( $offset >= $len ) {
			return false;
		}

		$type = $buf[ $offset ];

		switch ( $type ) {
			case 'N':
				if ( substr( $buf, $offset, 2 ) === 'N;' ) {
					$offset += 2;
					return 'N;';
				}
				return false;

			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$semi = strpos( $buf, ';', $offset );
				if ( false === $semi ) {
					return false;
				}
				$token  = substr( $buf, $offset, $semi - $offset + 1 );
				$offset = $semi + 1;
				return $token;

			case 's':
				if ( ! preg_match( '/\Gs:(\d+):"/A', $buf, $m, 0, $offset ) ) {
					return false;
				}
				$str_len = (int) $m[1];
				$val_pos = $offset + strlen( $m[0] );
				if ( $val_pos + $str_len + 2 > $len || substr( $buf, $val_pos + $str_len, 2 ) !== '";' ) {
					return false;
				}
				$raw_str = substr( $buf, $val_pos, $str_len );
				$offset  = $val_pos + $str_len + 2;

				// Handle nested serialized strings inside serialized strings!
				$new_str = self::replace_value( $raw_str, $pairs );
				return 's:' . strlen( $new_str ) . ':"' . $new_str . '";';

			case 'a':
				if ( ! preg_match( '/\Ga:(\d+):\{/A', $buf, $m, 0, $offset ) ) {
					return false;
				}
				$count  = (int) $m[1];
				$offset += strlen( $m[0] );
				$out    = 'a:' . $count . ':{';

				for ( $i = 0; $i < $count; $i++ ) {
					$k = self::rewrite_serialized_token( $buf, $offset, $pairs );
					$v = self::rewrite_serialized_token( $buf, $offset, $pairs );
					if ( false === $k || false === $v ) {
						return false;
					}
					$out .= $k . $v;
				}

				if ( $offset >= $len || '}' !== $buf[ $offset ] ) {
					return false;
				}
				++$offset;
				return $out . '}';

			case 'O':
				if ( ! preg_match( '/\GO:(\d+):"([^"]*)":(\d+):\{/A', $buf, $m, 0, $offset ) ) {
					return false;
				}
				$cls_len = (int) $m[1];
				$cls     = $m[2];
				if ( strlen( $cls ) !== $cls_len ) {
					return false;
				}
				$prop_count = (int) $m[3];
				$offset    += strlen( $m[0] );
				$out        = 'O:' . $cls_len . ':"' . $cls . '":' . $prop_count . ':{';

				for ( $i = 0; $i < $prop_count; $i++ ) {
					$k = self::rewrite_serialized_token( $buf, $offset, $pairs );
					$v = self::rewrite_serialized_token( $buf, $offset, $pairs );
					if ( false === $k || false === $v ) {
						return false;
					}
					$out .= $k . $v;
				}

				if ( $offset >= $len || '}' !== $buf[ $offset ] ) {
					return false;
				}
				++$offset;
				return $out . '}';

			case 'E':
				// PHP 8.1 enum case: holds a class and case name only.
				if ( ! preg_match( '/\GE:(\d+):"/A', $buf, $m, 0, $offset ) ) {
					return false;
				}
				$token_len = strlen( $m[0] ) + (int) $m[1] + 2;
				$token     = substr( $buf, $offset, $token_len );
				if ( substr( $token, -2 ) !== '";' ) {
					return false;
				}
				$offset += $token_len;
				return $token;

			case 'C':
				// Custom-serialized object: its private format is unknown, so it is kept unchanged.
				if ( ! preg_match( '/\GC:\d+:"[^"]*":(\d+):\{/A', $buf, $m, 0, $offset ) ) {
					return false;
				}
				$token_len = strlen( $m[0] ) + (int) $m[1] + 1;
				$token     = substr( $buf, $offset, $token_len );
				if ( substr( $token, -1 ) !== '}' ) {
					return false;
				}
				$offset += $token_len;
				return $token;

			default:
				return false;
		}
	}
}
