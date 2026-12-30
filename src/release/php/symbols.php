<?php
/**
 * Prints every function, class, method, hook and REST route in a directory as JSON. Files are tokenized, never executed.
 *
 * Usage: php symbols.php <directory>
 */

$root  = rtrim( str_replace( '\\', '/', (string) realpath( $argv[1] ?? '' ) ), '/' );
$files = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
	$path = str_replace( '\\', '/', $f->getPathname() );
	if ( 'php' === $f->getExtension() && ! preg_match( '~/(vendor|node_modules|patterns)/|\.asset\.php$~', $path ) ) {
		$files[] = $path;
	}
}
sort( $files );
$out = array( 'symbols' => array(), 'hooks' => array(), 'listeners' => array() );

/** Splits a docblock into its description and tags. */
function lf_doc( string $doc ): array {
	$lines = array_map( static fn( $l ) => rtrim( preg_replace( '~^\s*(/\*\*|\*/|\*)\s?~', '', $l ) ), explode( "\n", str_replace( "\r", '', $doc ) ) );
	$text  = array();
	$tags  = array();
	foreach ( $lines as $l ) {
		$l = rtrim( str_replace( '*/', '', $l ) );
		if ( preg_match( '~^\s*@(\w[\w-]*)\s*(.*)$~', $l, $m ) ) {
			$tags[] = array( $m[1], trim( $m[2] ) );
		} elseif ( $tags && '' !== trim( $l ) ) {
			$tags[ count( $tags ) - 1 ][1] .= ' ' . trim( $l );
		} elseif ( ! $tags ) {
			$text[] = $l;
		}
	}
	return array( 'text' => trim( implode( "\n", $text ) ), 'tags' => $tags );
}

foreach ( $files as $file ) {
	$rel       = substr( $file, strlen( $root ) + 1 );
	$tokens    = PhpToken::tokenize( file_get_contents( $file ) );
	$n         = count( $tokens );
	$namespace = '';
	$class     = '';
	$class_at  = -1;
	$depth     = 0;
	$doc       = '';
	$mods      = array();
	$next      = static function ( int $i ) use ( $tokens, $n ): int {
		for ( ++$i; $i < $n; $i++ ) {
			if ( ! $tokens[ $i ]->isIgnorable() ) {
				return $i;
			}
		}
		return $n - 1;
	};
	for ( $i = 0; $i < $n; $i++ ) {
		$t = $tokens[ $i ];
		if ( T_DOC_COMMENT === $t->id ) {
			$doc = $t->text;
			continue;
		}
		if ( $t->is( array( T_WHITESPACE, T_COMMENT ) ) ) {
			continue;
		}
		if ( $t->is( array( T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT, T_READONLY ) ) ) {
			$mods[] = strtolower( $t->text );
			continue;
		}
		if ( '{' === $t->text || T_CURLY_OPEN === $t->id || T_DOLLAR_OPEN_CURLY_BRACES === $t->id ) {
			++$depth;
		} elseif ( '}' === $t->text ) {
			--$depth;
			if ( $class && $depth === $class_at ) {
				$class    = '';
				$class_at = -1;
			}
		}
		if ( T_NAMESPACE === $t->id ) {
			$namespace = $tokens[ $next( $i ) ]->text;
		}
		if ( $t->is( array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ) ) ) {
			$prev = $i - 1;
			while ( $prev > 0 && $tokens[ $prev ]->isIgnorable() ) {
				--$prev;
			}
			if ( T_DOUBLE_COLON !== $tokens[ $prev ]->id ) {
				$k     = $next( $i );
				$anon  = T_NEW === $tokens[ $prev ]->id || ! $tokens[ $k ]->is( T_STRING );
				$class = $anon ? '(module object)' : $tokens[ $k ]->text;
				if ( -1 === $class_at ) {
					$class_at = $depth;
				}
				if ( ! $anon ) {
					$out['symbols'][] = array( 'type' => strtolower( $t->text ), 'name' => $class, 'namespace' => $namespace, 'class' => '', 'file' => $rel, 'line' => $t->line, 'visibility' => 'public', 'params' => array(), 'returns' => '', 'doc' => lf_doc( $doc ) );
				}
			}
		}
		if ( T_FUNCTION === $t->id ) {
			$k = $next( $i );
			if ( '&' === $tokens[ $k ]->text ) {
				$k = $next( $k );
			}
			if ( '(' !== $tokens[ $k ]->text ) {
				$name   = $tokens[ $k ]->text;
				$params = array();
				$p      = $next( $k );
				$level  = 0;
				for ( ; $p < $n; $p++ ) {
					if ( in_array( $tokens[ $p ]->text, array( '(', '[' ), true ) ) {
						++$level;
					} elseif ( in_array( $tokens[ $p ]->text, array( ')', ']' ), true ) ) {
						if ( 0 === --$level ) {
							break;
						}
					} elseif ( 1 === $level && T_VARIABLE === $tokens[ $p ]->id ) {
						$params[] = $tokens[ $p ]->text;
					}
				}
				$returns = '';
				$r       = $next( $p );
				if ( ':' === $tokens[ $r ]->text ) {
					for ( ++$r; $r < $n && ! in_array( $tokens[ $r ]->text, array( '{', ';' ), true ); $r++ ) {
						$returns .= $tokens[ $r ]->text;
					}
				}
				$vis              = array_values( array_intersect( $mods, array( 'protected', 'private' ) ) )[0] ?? 'public';
				$out['symbols'][] = array( 'type' => $class ? 'method' : 'function', 'name' => $name, 'namespace' => $namespace, 'class' => $class, 'file' => $rel, 'line' => $t->line, 'visibility' => $vis, 'params' => $params, 'returns' => trim( $returns ), 'doc' => lf_doc( $doc ) );
			}
		}
		if ( T_STRING === $t->id && in_array( $t->text, array( 'do_action', 'apply_filters', 'add_action', 'add_filter', 'register_rest_route' ), true ) ) {
			$k = $next( $i );
			if ( '(' === $tokens[ $k ]->text ) {
				$a    = $next( $k );
				$name = '';
				while ( $a < $n && ',' !== $tokens[ $a ]->text && ')' !== $tokens[ $a ]->text ) {
					$name .= $tokens[ $a ]->text;
					++$a;
				}
				$item = array( 'kind' => $t->text, 'name' => trim( $name, " \t\n'\"" ), 'file' => $rel, 'line' => $t->line );
				if ( in_array( $t->text, array( 'do_action', 'apply_filters' ), true ) ) {
					$out['hooks'][] = $item + array( 'doc' => lf_doc( $doc ) );
				} else {
					$out['listeners'][] = $item;
				}
			}
		}
		if ( in_array( $t->text, array( ';', '{', '}' ), true ) ) {
			$doc  = '';
			$mods = array();
		}
	}
}
echo json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
