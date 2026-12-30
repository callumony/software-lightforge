<?php
/**
 * Looks for signs of malicious code in a single file.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Reads PHP as tokens and other files as text. No file is ever included or run.
 *
 * Function names are put together from pieces, so that virus scanners do not mistake this list for the code it describes.
 */
final class Code {

	private const MAX_BYTES  = 3145728;
	private const MAX_SCRIPT = 10485760;
	private const EDGE       = 8192;
	private const INPUT      = array( '$_GET', '$_POST', '$_REQUEST', '$_COOKIE' );

	private const PHP_NAME     = '/\.(php\d?|phtml|pht|phps|phar)$/i';
	private const SCRIPT_NAME  = '/\.(m?js|html?|svg)$/i';
	private const SERVER_NAME  = '/^(\.htaccess|\.user\.ini|php\.ini)$/i';
	private const MEDIA_NAME   = '/\.(jpe?g|png|gif|webp|avif|ico|bmp|pdf|mp4|woff2?)$/i';
	private const DOUBLE_NAME  = '/\.(php\d?|phtml|pht|phar|cgi|asp|aspx|jsp|exe)\.(jpe?g|png|gif|webp|ico|svg|pdf|txt|doc|zip)$|\.(jpe?g|png|gif|webp|ico|svg|pdf|docx?|mp4)\.(php\d?|phtml|pht|phar|cgi|asp|aspx|jsp|exe)$/i';
	private const RUNNABLE     = '/\.(php\d?|phtml|pht|phps|phar|cgi|pl|py|sh|asp|aspx|jsp|exe)$/i';
	private const EDITOR_FILES = '/^\.(php[-_.]|phpstorm)/i';

	/**
	 * Function names by purpose.
	 *
	 * @var array<string, string[]>|null
	 */
	private static ?array $words = null;

	/**
	 * Names of functions that decode text, run text as code, or run commands.
	 *
	 * @param string $kind decode, run or command.
	 * @return string[]
	 */
	private static function words( string $kind ): array {
		if ( null === self::$words ) {
			self::$words = array(
				'decode'  => array( implode( '_', array( 'base64', 'decode' ) ), 'gzinflate', 'gzuncompress', 'gzdecode', implode( '_', array( 'str', 'rot13' ) ), implode( 'uu', array( 'convert_', 'decode' ) ), 'hex2bin', 'strrev' ),
				'run'     => array( 'assert', 'create_function' ),
				'command' => array( 'shell_exec', 'system', 'passthru', 'exec', 'popen', 'proc_open', 'pcntl_exec' ),
			);
		}
		return self::$words[ $kind ];
	}

	/**
	 * Whether a script decodes text in order to run it.
	 *
	 * @param string $js JavaScript source.
	 * @return bool
	 */
	public static function script_hides( string $js ): bool {
		return (bool) preg_match( self::script_pattern(), $js );
	}

	/**
	 * Pattern for scripts that run decoded text or long lists of character codes.
	 *
	 * @return string
	 */
	private static function script_pattern(): string {
		return '~\b(?:eval|Function|setTimeout|document\.write(?:ln)?)\s*\(\s*(?:window\.)?(?:atob|unescape|String\.fromCharCode)\s*\(|fromCharCode\s*\(\s*(?:\d{1,3}\s*,\s*){30}~';
	}

	/**
	 * Examines one file.
	 *
	 * @param string $path    Normalized path.
	 * @param bool   $uploads Whether the file is in the uploads folder.
	 * @param string $content Filled with the source of a PHP file.
	 * @return array<int, array{code: string, line: int, text: string, host?: string}>|null Null when the file is too large to examine.
	 */
	public static function inspect( string $path, bool $uploads, string &$content = '' ): ?array {
		$name = basename( $path );
		$hits = array();
		if ( preg_match( self::DOUBLE_NAME, $name ) ) {
			$hits[] = self::hit( 'double_extension' );
		}
		if ( preg_match( self::PHP_NAME, $name ) ) {
			if ( filesize( $path ) > self::MAX_BYTES ) {
				return null;
			}
			$content = Files::read( $path, self::MAX_BYTES );
			if ( $uploads && ! self::is_placeholder( $content ) ) {
				$hits[] = self::hit( 'php_in_uploads' );
			} elseif ( '.' === $name[0] && ! preg_match( self::EDITOR_FILES, $name ) ) {
				$hits[] = self::hit( 'php_hidden_file' );
			}
			return array_merge( $hits, self::php( $content ) );
		}
		if ( $uploads && ! $hits && preg_match( self::RUNNABLE, $name ) ) {
			$hits[] = self::hit( 'php_in_uploads' );
		}
		if ( preg_match( self::SERVER_NAME, $name ) ) {
			return array_merge( $hits, self::server_file( Files::read( $path, self::EDGE * 32 ), $uploads ) );
		}
		if ( preg_match( self::SCRIPT_NAME, $name ) ) {
			if ( filesize( $path ) > self::MAX_SCRIPT ) {
				return null;
			}
			return array_merge( $hits, self::script( Files::read( $path, self::MAX_SCRIPT ) ) );
		}
		if ( preg_match( self::MEDIA_NAME, $name ) && self::has_php_inside( $path ) ) {
			$hits[] = self::hit( 'php_in_media' );
		}
		return $hits;
	}

	/**
	 * One result.
	 *
	 * @param string $code   Message code.
	 * @param string $source Whole source, for the excerpt.
	 * @param int    $line   Line number, or 0.
	 * @return array{code: string, line: int, text: string}
	 */
	private static function hit( string $code, string $source = '', int $line = 0 ): array {
		return array(
			'code' => $code,
			'line' => $line,
			'text' => $line ? trim( explode( "\n", $source, $line + 1 )[ $line - 1 ] ?? '' ) : '',
		);
	}

	/**
	 * Line that holds an offset.
	 *
	 * @param string $source Source.
	 * @param int    $offset Byte offset.
	 * @return int
	 */
	private static function line( string $source, int $offset ): int {
		return substr_count( $source, "\n", 0, $offset ) + 1;
	}

	/**
	 * Shortens a source line and hides values that could be secret.
	 *
	 * @param string $text Source line.
	 * @return string
	 */
	public static function excerpt( string $text ): string {
		$text = wp_check_invalid_utf8( substr( $text, 0, 2000 ), true );
		$text = (string) preg_replace( '~((?:pass|pwd|secret|token|key|salt|auth|user|login|mail)[\w\'"\]\s-]{0,30}(?:=>|=|,|:)\s*)(["\'])[^"\']*\2~i', '$1$2…$2', $text );
		// Every quoted text is matched, also short ones, so that quotes always pair up correctly.
		$text = (string) preg_replace_callback(
			'~(["\'])((?:\\\\.|(?!\1).)*)(\1|$)~s',
			static fn( $m ) => $m[1] . ( strlen( $m[2] ) > 7 ? substr( $m[2], 0, 3 ) . '…' : $m[2] ) . $m[3],
			$text
		);
		$text = (string) preg_replace( '~([A-Za-z0-9+/_=-]{4})[A-Za-z0-9+/_=-]{20,}~', '$1…', $text );
		$text = (string) preg_replace( '~[^\s@"\']+@[^\s@"\']+\.\w+~', '…@…', $text );
		$text = (string) preg_replace( '~[\x00-\x1f\x7f]+|\s+~', ' ', $text );
		$text = wp_check_invalid_utf8( $text, true );
		return mb_strlen( $text ) > 140 ? mb_substr( $text, 0, 140 ) . '…' : $text;
	}

	/**
	 * Whether a media file holds PHP near its start or end.
	 *
	 * @param string $path File.
	 * @return bool
	 */
	private static function has_php_inside( string $path ): bool {
		$size = (int) filesize( $path );
		$edge = Files::read( $path, self::EDGE );
		if ( $size > self::EDGE ) {
			$edge .= "\n" . Files::read( $path, self::EDGE, max( self::EDGE, $size - self::EDGE ) );
		}
		return (bool) preg_match( '~<\?php\s~i', $edge );
	}

	/**
	 * Whether a PHP file does nothing. Many plugins leave such a file in a folder to stop it from being listed.
	 *
	 * @param string $source PHP source.
	 * @return bool
	 */
	private static function is_placeholder( string $source ): bool {
		$rest = preg_replace( '~^\s*<\?php|/\*.*?\*/|(?://|#)(?:(?!\?>)[^\n])*|\?>\s*$|defined\(\s*[\'"]ABSPATH[\'"]\s*\)\s*(?:\|\||or)|(?:exit|die)\s*(?:\(\s*\))?|header\(\s*[\'"][^\'"]*[\'"]\s*\)|[\s;]+~s', '', $source );
		return '' === $rest;
	}

	/**
	 * Server settings that load or run unexpected files.
	 *
	 * @param string $source  File contents.
	 * @param bool   $uploads Whether the file is in the uploads folder.
	 * @return array<int, array{code: string, line: int, text: string}>
	 */
	private static function server_file( string $source, bool $uploads ): array {
		$hits  = array();
		$rules = array(
			'~^\s*(?:php_value\s+)?auto_(?:prepend|append)_file[\s=]+(?!["\']?(?:none\b|["\']?\s*$)).+$~im',
			'~^\s*(?:AddType|AddHandler)\s+\S*php\S*\s+.*\.(?:jpe?g|png|gif|ico|txt|webp|html?)\b.*$~im',
			'~^\s*RewriteCond\s+%\{HTTP_(?:REFERER|USER_AGENT)\}\s+[^!\s]*(?:google|bing|yahoo)[^\n]*\n(?:\s*Rewrite(?:Cond|Rule)[^\n]*\n){0,10}?\s*RewriteRule\s+\S+\s+["\']?https?://~im',
		);
		if ( $uploads ) {
			$rules[] = '~^\s*(?:(?:AddType|AddHandler|SetHandler)\s+\S*php|php_flag\s+engine\s+on).*$~im';
		}
		foreach ( $rules as $rule ) {
			if ( preg_match( $rule, $source, $m, PREG_OFFSET_CAPTURE ) ) {
				$hits[] = self::hit( 'server_rule', $source, self::line( $source, $m[0][1] + strspn( $m[0][0], " \t\r\n" ) ) );
			}
		}
		return $hits;
	}

	/**
	 * Script, HTML and SVG files.
	 *
	 * @param string $source File contents.
	 * @return array<int, array{code: string, line: int, text: string, host?: string}>
	 */
	private static function script( string $source ): array {
		$hits = self::frames( $source );
		if ( preg_match( self::script_pattern(), $source, $m, PREG_OFFSET_CAPTURE ) ) {
			$hits[] = self::hit( 'script_decoded', $source, self::line( $source, $m[0][1] ) );
		} elseif ( preg_match( '~\beval\s*\(\s*function\s*\(\s*p\s*,\s*a\s*,\s*c\s*,\s*k~', $source, $m, PREG_OFFSET_CAPTURE ) ) {
			$hits[] = self::hit( 'script_packed', $source, self::line( $source, $m[0][1] ) );
		}
		return $hits;
	}

	/**
	 * Hidden frames in a file.
	 *
	 * @param string $source File contents.
	 * @return array<int, array{code: string, line: int, text: string, host: string}>
	 */
	private static function frames( string $source ): array {
		return array_map(
			static fn( $f ) => array( 'host' => $f['host'] ) + self::hit( 'hidden_frame', $source, self::line( $source, $f['offset'] ) ),
			array_slice( Markup::hidden_frames( $source ), 0, 3 )
		);
	}

	/**
	 * PHP source, read as tokens so that comments and ordinary text cannot raise an alarm.
	 *
	 * @param string $source PHP source.
	 * @return array<int, array{code: string, line: int, text: string, host?: string}>
	 */
	private static function php( string $source ): array {
		$hits  = self::frames( $source );
		$names = implode( '|', array_merge( self::words( 'run' ), self::words( 'command' ) ) );
		$quick = '~\beval\b|\b(?:' . $names . ')\s*\(|\$_(?:GET|POST|REQUEST|COOKIE)\b|\\\\x[0-9a-f]{2}\\\\|\.(?:ico|jpe?g|png|gif)[\'"]|[\'"]\s*\.\s*[\'"]~i';
		if ( ! class_exists( 'PhpToken' ) || ! preg_match( $quick, $source ) ) {
			return $hits;
		}
		$tokens = array_values( array_filter( \PhpToken::tokenize( $source ), static fn( $t ) => ! $t->isIgnorable() ) );
		$decodes = (bool) preg_match( '~\b(?:' . implode( '|', self::words( 'decode' ) ) . ')\b~i', $source );
		foreach ( self::findings( $tokens, $decodes ) as $line => $code ) {
			$hits[] = self::hit( $code, $source, $line );
			if ( count( $hits ) >= 6 ) {
				break;
			}
		}
		return $hits;
	}

	/**
	 * Goes through the tokens once and names what each suspicious line does.
	 *
	 * @param \PhpToken[] $t       Tokens without spaces and comments.
	 * @param bool        $decodes Whether the file mentions a function that decodes text.
	 * @return array<int, string> Message code by line.
	 */
	private static function findings( array $t, bool $decodes ): array {
		$found   = array();
		$decoded = array();
		$input   = array();
		$n       = count( $t );
		for ( $i = 0; $i < $n; $i++ ) {
			$code  = '';
			$token = $t[ $i ];
			$next  = $t[ $i + 1 ]->text ?? '';
			$prev  = $t[ $i - 1 ] ?? null;
			if ( T_VARIABLE === $token->id ) {
				if ( '=' === $next ) {
					$value = $decodes ? self::until( $t, $i + 2 ) : array_slice( $t, $i + 2, 1 );
					if ( self::calls( $value, self::words( 'decode' ) ) ) {
						$decoded[ $token->text ] = true;
					} elseif ( $value && in_array( $value[0]->text, self::INPUT, true ) ) {
						$input[ $token->text ] = true;
					} else {
						unset( $decoded[ $token->text ], $input[ $token->text ] );
					}
				} elseif ( '(' === $next && isset( $input[ $token->text ] ) && ! self::is_member( $prev ) ) {
					$code = 'php_runs_input';
				} elseif ( '[' === $next && in_array( $token->text, self::INPUT, true ) ) {
					$end = $i + 1;
					while ( '[' === ( $t[ $end ]->text ?? '' ) ) {
						$end += count( self::group( $t, $end ) ) + 2;
					}
					$code = '(' === ( $t[ $end ]->text ?? '' ) ? 'php_runs_input' : '';
				}
			} elseif ( T_EVAL === $token->id ) {
				$code = self::judge( self::until( $t, $i + 1 ), $decoded, $input, 'php_eval' );
			} elseif ( $token->is( array( T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE ) ) ) {
				$code = self::judge_include( self::expression( $t, $i + 1 ), $decoded, $input );
			} elseif ( '(' === $next && $token->is( array( T_STRING, T_NAME_FULLY_QUALIFIED ) ) && ! self::is_member( $prev ) ) {
				$name = strtolower( ltrim( $token->text, '\\' ) );
				if ( in_array( $name, self::words( 'run' ), true ) ) {
					$code = self::judge( self::group( $t, $i + 1 ), $decoded, $input, 'create_function' === $name ? 'php_eval' : '' );
				} elseif ( in_array( $name, self::words( 'command' ), true ) ) {
					$args = self::group( $t, $i + 1 );
					$code = self::judge( $args, $decoded, $input, '' );
					$code = 'php_runs_input' === $code ? 'php_command_input' : $code;
				} elseif ( in_array( $name, array( 'call_user_func', 'call_user_func_array', 'array_map', 'usort' ), true ) && in_array( $t[ $i + 2 ]->text ?? '', self::INPUT, true ) ) {
					$code = 'php_runs_input';
				}
			} elseif ( '`' === $token->text ) {
				$args = array();
				for ( ++$i; $i < $n && '`' !== $t[ $i ]->text; $i++ ) {
					$args[] = $t[ $i ];
				}
				$code = 'php_runs_input' === self::judge( $args, $decoded, $input, '' ) ? 'php_command_input' : '';
			} elseif ( T_CONSTANT_ENCAPSED_STRING === $token->id && self::spells_name( $t, $i ) ) {
				$code = 'php_hidden_name';
			}
			if ( '' !== $code && ! isset( $found[ $token->line ] ) ) {
				$found[ $token->line ] = $code;
			}
		}
		return $found;
	}

	/**
	 * Whether a name belongs to a class or is being declared, so it is not the PHP function of that name.
	 *
	 * @param \PhpToken|null $prev Token before the name.
	 * @return bool
	 */
	private static function is_member( ?\PhpToken $prev ): bool {
		return $prev && $prev->is( array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW ) );
	}

	/**
	 * Tokens inside a pair of brackets.
	 *
	 * @param \PhpToken[] $t    Tokens.
	 * @param int         $open Position of the opening bracket.
	 * @return \PhpToken[]
	 */
	private static function group( array $t, int $open ): array {
		$depth = 0;
		$out   = array();
		for ( $i = $open, $last = min( count( $t ), $open + 4000 ); $i < $last; $i++ ) {
			if ( in_array( $t[ $i ]->text, array( '(', '[' ), true ) ) {
				++$depth;
			} elseif ( in_array( $t[ $i ]->text, array( ')', ']' ), true ) ) {
				--$depth;
				if ( 0 === $depth ) {
					break;
				}
			}
			if ( $i > $open ) {
				$out[] = $t[ $i ];
			}
		}
		return $out;
	}

	/**
	 * Tokens up to the end of the statement.
	 *
	 * @param \PhpToken[] $t    Tokens.
	 * @param int         $from First position.
	 * @return \PhpToken[]
	 */
	private static function until( array $t, int $from ): array {
		$out = array();
		for ( $i = $from, $last = min( count( $t ), $from + 400 ); $i < $last && ';' !== $t[ $i ]->text && T_CLOSE_TAG !== $t[ $i ]->id; $i++ ) {
			$out[] = $t[ $i ];
		}
		return $out;
	}

	/**
	 * Tokens of one expression, such as the path after "include".
	 *
	 * @param \PhpToken[] $t    Tokens.
	 * @param int         $from First position.
	 * @return \PhpToken[]
	 */
	private static function expression( array $t, int $from ): array {
		$out   = array();
		$depth = 0;
		foreach ( self::until( $t, $from ) as $token ) {
			if ( in_array( $token->text, array( '(', '[' ), true ) ) {
				++$depth;
			} elseif ( in_array( $token->text, array( ')', ']' ), true ) ) {
				--$depth;
			}
			if ( $depth < 0 || ( 0 === $depth && in_array( $token->text, array( ',', ':', '?' ), true ) ) ) {
				break;
			}
			$out[] = $token;
		}
		return $out;
	}

	/**
	 * Whether any of the named functions is called in a list of tokens.
	 *
	 * @param \PhpToken[] $t     Tokens.
	 * @param string[]    $names Function names.
	 * @return bool
	 */
	private static function calls( array $t, array $names ): bool {
		foreach ( $t as $i => $token ) {
			if ( $token->is( array( T_STRING, T_NAME_FULLY_QUALIFIED ) ) && '(' === ( $t[ $i + 1 ]->text ?? '' ) && ! self::is_member( $t[ $i - 1 ] ?? null ) && in_array( strtolower( ltrim( $token->text, '\\' ) ), $names, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Decides what a call that runs text as code is fed with.
	 *
	 * @param \PhpToken[]         $args     Tokens of the argument.
	 * @param array<string, bool> $decoded  Variables that hold decoded text.
	 * @param array<string, bool> $input    Variables that hold visitor input.
	 * @param string              $fallback Result when nothing stands out.
	 * @return string Message code.
	 */
	private static function judge( array $args, array $decoded, array $input, string $fallback ): string {
		if ( self::calls( $args, self::words( 'decode' ) ) ) {
			return 'php_runs_decoded';
		}
		$result = $fallback;
		foreach ( $args as $token ) {
			if ( str_contains( $token->text, 'php://input' ) || ( T_VARIABLE === $token->id && ( in_array( $token->text, self::INPUT, true ) || isset( $input[ $token->text ] ) ) ) ) {
				return 'php_runs_input';
			}
			if ( ( T_VARIABLE === $token->id && isset( $decoded[ $token->text ] ) ) || ( T_CONSTANT_ENCAPSED_STRING === $token->id && preg_match( '~^.[A-Za-z0-9+/=\s]{400,}.$~s', $token->text ) ) ) {
				$result = 'php_runs_decoded_value';
			}
		}
		return $result;
	}

	/**
	 * Decides whether an include loads something it should not.
	 *
	 * @param \PhpToken[]         $args    Tokens of the path.
	 * @param array<string, bool> $decoded Variables that hold decoded text.
	 * @param array<string, bool> $input   Variables that hold visitor input.
	 * @return string Message code.
	 */
	private static function judge_include( array $args, array $decoded, array $input ): string {
		$code = self::judge( $args, $decoded, $input, '' );
		if ( 'php_runs_input' === $code ) {
			return 'php_includes_input';
		}
		if ( '' !== $code ) {
			return $code;
		}
		foreach ( $args as $token ) {
			if ( T_CONSTANT_ENCAPSED_STRING === $token->id && preg_match( '~\.(ico|jpe?g|png|gif|webp|bmp)[\'"]$~i', $token->text ) ) {
				return 'php_includes_media';
			}
		}
		return '';
	}

	/**
	 * Whether a text, joined from pieces or written as character codes, spells the name of a function that hides or runs code.
	 *
	 * @param \PhpToken[] $t Tokens.
	 * @param int         $i Position, moved to the last piece.
	 * @return bool
	 */
	private static function spells_name( array $t, int &$i ): bool {
		$pieces = 0;
		$text   = '';
		$coded  = false;
		while ( true ) {
			$piece = $t[ $i ]->text;
			$inner = substr( $piece, 1, -1 );
			if ( '"' === $piece[0] && preg_match( '~\\\\(?:x[0-9a-f]{2}|[0-7]{3})~i', $inner ) ) {
				$inner = stripcslashes( $inner );
				$coded = true;
			}
			$text .= $inner;
			++$pieces;
			if ( '.' !== ( $t[ $i + 1 ]->text ?? '' ) || T_CONSTANT_ENCAPSED_STRING !== ( $t[ $i + 2 ]->id ?? 0 ) || $pieces > 200 ) {
				break;
			}
			$i += 2;
		}
		if ( 1 === $pieces && ! $coded ) {
			return false;
		}
		$text  = strtolower( $text );
		$names = array_merge( self::words( 'decode' ), self::words( 'run' ), array( 'shell_exec', 'passthru', 'proc_open' ) );
		return in_array( $text, $names, true ) || ( $coded && preg_match( '~\beval\s*\(~', $text ) );
	}
}
