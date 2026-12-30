<?php
/**
 * Strict reader for database files.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Needs direct, streamed file access; failures are handled from return values; messages are escaped where they are shown.

/**
 * Reads the three statements that Dump writes, one per line, and returns their contents as data.
 *
 * The text of a statement is never sent to the database. Loader writes new statements from the data, so a file that
 * somebody else made cannot run anything.
 */
final class Reader {

	/** Longest accepted line. */
	private const MAX = 48 * MB_IN_BYTES;

	/**
	 * Open file.
	 *
	 * @var resource
	 */
	private $handle;

	/**
	 * Position after the last statement.
	 *
	 * @var int
	 */
	private int $offset;

	/**
	 * Current line.
	 *
	 * @var string
	 */
	private string $line = '';

	/**
	 * Position in the current line.
	 *
	 * @var int
	 */
	private int $at = 0;

	/**
	 * Opens a file.
	 *
	 * @param string $file   File.
	 * @param int    $offset Position to start from.
	 * @throws Problem When it cannot be read.
	 */
	public function __construct( string $file, int $offset = 0 ) {
		$handle = @fopen( $file, 'rb' );
		if ( ! $handle || 0 !== fseek( $handle, $offset ) ) {
			throw new Problem( __( 'A file that this backup needs is missing.', 'liteforge-site-tools' ), 'lfst_backup_missing' );
		}
		$this->handle = $handle;
		$this->offset = $offset;
	}

	/**
	 * Closes the file.
	 */
	public function __destruct() {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle );
		}
	}

	/**
	 * Position after the last statement.
	 *
	 * @return int
	 */
	public function offset(): int {
		return $this->offset;
	}

	/**
	 * Reads the next statement.
	 *
	 * A value is a pair of kind ("null", "number", "text" or "binary") and content.
	 *
	 * @return array<string, mixed>|null Null at the end. Key "do" is "create" (name, tokens), "insert" (table, columns,
	 *                                   rows) or "append" (table, column, value, key).
	 * @throws Problem When the file holds anything else.
	 */
	public function next(): ?array {
		while ( true ) {
			$line = fgets( $this->handle, self::MAX );
			if ( false === $line ) {
				return null;
			}
			$this->offset += strlen( $line );
			if ( "\n" === $line || ( str_starts_with( $line, '-- ' ) && str_ends_with( $line, "\n" ) ) ) {
				continue;
			}
			if ( ! str_ends_with( $line, ";\n" ) ) {
				throw $this->refuse( $line );
			}
			$this->line = substr( $line, 0, -2 );
			$this->at   = 0;
			if ( str_starts_with( $line, 'CREATE TABLE ' ) ) {
				return array( 'do' => 'create' ) + Ddl::parse( $this->line );
			}
			if ( $this->skip( 'INSERT INTO ' ) ) {
				return $this->insert();
			}
			if ( $this->skip( 'UPDATE ' ) ) {
				return $this->append();
			}
			throw $this->refuse( $line );
		}
	}

	/**
	 * Reads the rest of an INSERT.
	 *
	 * @return array<string, mixed>
	 * @throws Problem When it has another form.
	 */
	private function insert(): array {
		$table = $this->name();
		$this->need( ' (' );
		$columns = array( $this->name() );
		while ( $this->skip( ', ' ) ) {
			$columns[] = $this->name();
		}
		$this->need( ') VALUES ' );
		$rows  = array();
		$count = count( $columns );
		do {
			$this->need( '(' );
			$row = array( $this->value() );
			while ( $this->skip( ', ' ) ) {
				$row[] = $this->value();
			}
			$this->need( ')' );
			if ( count( $row ) !== $count ) {
				throw $this->refuse( $this->line );
			}
			$rows[] = $row;
		} while ( $this->skip( ', ' ) );
		$this->finish();
		return array(
			'do'      => 'insert',
			'table'   => $table,
			'columns' => $columns,
			'rows'    => $rows,
		);
	}

	/**
	 * Reads the rest of an UPDATE that adds a piece to a large value.
	 *
	 * @return array<string, mixed>
	 * @throws Problem When it has another form.
	 */
	private function append(): array {
		$table = $this->name();
		$this->need( ' SET ' );
		$column = $this->name();
		$this->need( ' = CONCAT(' );
		if ( $this->name() !== $column ) {
			throw $this->refuse( $this->line );
		}
		$this->need( ', ' );
		$value = $this->value();
		$this->need( ') WHERE ' );
		$key = array();
		do {
			$name = $this->name();
			$this->need( ' = ' );
			$key[ $name ] = $this->value();
		} while ( $this->skip( ' AND ' ) );
		$this->finish();
		return array(
			'do'     => 'append',
			'table'  => $table,
			'column' => $column,
			'value'  => $value,
			'key'    => $key,
		);
	}

	/**
	 * Skips text when it comes next.
	 *
	 * @param string $text Expected text.
	 * @return bool
	 */
	private function skip( string $text ): bool {
		if ( 0 !== substr_compare( $this->line, $text, min( $this->at, strlen( $this->line ) ), strlen( $text ) ) ) {
			return false;
		}
		$this->at += strlen( $text );
		return true;
	}

	/**
	 * Skips text that has to come next.
	 *
	 * @param string $text Expected text.
	 * @return void
	 * @throws Problem When something else comes next.
	 */
	private function need( string $text ): void {
		if ( ! $this->skip( $text ) ) {
			throw $this->refuse( substr( $this->line, $this->at, 40 ) );
		}
	}

	/**
	 * Checks that the statement ends here.
	 *
	 * @return void
	 * @throws Problem When more text follows.
	 */
	private function finish(): void {
		if ( strlen( $this->line ) !== $this->at ) {
			throw $this->refuse( substr( $this->line, $this->at, 40 ) );
		}
	}

	/**
	 * Reads a quoted name.
	 *
	 * @return string
	 * @throws Problem When there is none.
	 */
	private function name(): string {
		if ( ! preg_match( '/`((?:[^`\x00-\x1f]|``){1,128})`/A', $this->line, $found, 0, $this->at ) ) {
			throw $this->refuse( substr( $this->line, $this->at, 40 ) );
		}
		$this->at += strlen( $found[0] );
		return str_replace( '``', '`', $found[1] );
	}

	/**
	 * Reads a value.
	 *
	 * @return array{0: string, 1: string|null} Kind and content.
	 * @throws Problem When it is not a plain value.
	 */
	private function value(): array {
		if ( $this->skip( "'" ) ) {
			return array( 'text', $this->quoted() );
		}
		if ( $this->skip( 'NULL' ) ) {
			return array( 'null', null );
		}
		$kind = $this->skip( '_utf8mb4 0x' ) ? 'text' : ( $this->skip( '0x' ) ? 'binary' : 'number' );
		if ( 'number' !== $kind ) {
			$length = strspn( $this->line, '0123456789abcdef', $this->at );
			$value  = $length && 0 === $length % 2 ? (string) hex2bin( substr( $this->line, $this->at, $length ) ) : '';
			if ( '' === $value || ( 'text' === $kind && ! mb_check_encoding( $value, 'UTF-8' ) ) ) {
				throw $this->refuse( substr( $this->line, $this->at, 40 ) );
			}
			$this->at += $length;
			return array( $kind, $value );
		}
		if ( ! preg_match( '/' . Sql::NUMBER . '/A', $this->line, $found, 0, $this->at ) ) {
			throw $this->refuse( substr( $this->line, $this->at, 40 ) );
		}
		$this->at += strlen( $found[0] );
		return array( 'number', $found[0] );
	}

	/**
	 * Reads text up to its closing quote.
	 *
	 * @return string
	 * @throws Problem When it holds an unknown escape or raw special characters.
	 */
	private function quoted(): string {
		$start = $this->at;
		$plain = true;
		while ( true ) {
			$this->at += strcspn( $this->line, "'\\", $this->at );
			$mark      = $this->line[ $this->at ] ?? '';
			if ( "'" === $mark ) {
				break;
			}
			if ( '' === $mark || false === strpos( "\\'nr0Z", $this->line[ $this->at + 1 ] ?? ' ' ) ) {
				throw $this->refuse( substr( $this->line, $start, 40 ) );
			}
			$plain     = false;
			$this->at += 2;
		}
		$text = substr( $this->line, $start, $this->at - $start );
		++$this->at;
		if ( preg_match( '/[^\x20-\x7E]/', $text ) ) {
			throw $this->refuse( substr( $text, 0, 40 ) );
		}
		return $plain ? $text : strtr( $text, array_flip( Sql::ESCAPES ) );
	}

	/**
	 * The failure for a statement that is not accepted.
	 *
	 * @param string $what Text that is not accepted.
	 * @return Problem
	 */
	private function refuse( string $what ): Problem {
		/* translators: %s: start of the text that is not accepted. */
		return new Problem( sprintf( __( 'The database file holds something that a backup made here never contains, so nothing was restored. It starts with: %s', 'liteforge-site-tools' ), mb_substr( wp_check_invalid_utf8( $what, true ), 0, 40 ) ), 'lfst_backup_refused' );
	}
}
