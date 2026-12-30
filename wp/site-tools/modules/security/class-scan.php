<?php
/**
 * One scan in progress.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the position, the notes and the findings of a scan between steps.
 */
final class Scan {

	private const STATE = 'lfst_security_scan';
	private const FOUND = 'lfst_security_found';

	private const PER_CODE = 60;
	private const TOTAL    = 600;

	/**
	 * Position of the current check. Each check decides what it holds.
	 *
	 * @var array<string, mixed>
	 */
	public array $cursor = array();

	/**
	 * Facts that one check leaves for a later one.
	 *
	 * @var array<string, mixed>
	 */
	public array $notes = array();

	/**
	 * File being read, so that a file that stops PHP can be skipped next time.
	 *
	 * @var string
	 */
	public string $current = '';

	/**
	 * Whether a step is under way.
	 *
	 * @var bool
	 */
	public bool $busy = false;

	/**
	 * Everything about the scan except its findings.
	 *
	 * @var array<string, mixed>
	 */
	public array $state;

	/**
	 * Findings by identifier.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $found;

	/**
	 * Loads or creates a scan.
	 *
	 * @param array<string, mixed>                $state Stored state.
	 * @param array<string, array<string, mixed>> $found Stored findings.
	 */
	private function __construct( array $state, array $found ) {
		$this->state  = $state;
		$this->found  = $found;
		$this->cursor = $state['cursor'] ?? array();
		$this->notes  = $state['notes'] ?? array();
	}

	/**
	 * Starts a new scan.
	 *
	 * @param string $trigger manual or schedule.
	 * @return self
	 */
	public static function create( string $trigger ): self {
		$scan = new self(
			array(
				'id'       => wp_generate_uuid4(),
				'status'   => 'running',
				'trigger'  => $trigger,
				'started'  => time(),
				'updated'  => time(),
				'finished' => 0,
				'phase'    => 0,
				'progress' => 0.0,
				'tries'    => 0,
				'skip'     => array(),
				'checks'   => array(),
				'more'     => array(),
			),
			array()
		);
		$scan->save();
		return $scan;
	}

	/**
	 * Last scan, running or not.
	 *
	 * @return self|null
	 */
	public static function load(): ?self {
		$state = get_option( self::STATE );
		if ( ! is_array( $state ) || empty( $state['id'] ) ) {
			return null;
		}
		$found = get_option( self::FOUND );
		return new self( $state, is_array( $found ) ? $found : array() );
	}

	/**
	 * Stores the scan. A finished scan keeps only its summary.
	 *
	 * @return void
	 */
	public function save(): void {
		$running                = 'running' === $this->state['status'];
		$this->state['updated'] = time();
		$this->state['cursor']  = $running ? $this->cursor : array();
		$this->state['notes']   = $running ? $this->notes : array();
		update_option( self::STATE, $this->state, false );
		if ( $running ) {
			update_option( self::FOUND, $this->found, false );
		} else {
			delete_option( self::FOUND );
		}
	}

	/**
	 * Records a finding.
	 *
	 * The identifier depends on the content as well as the place, so a file that changes again is reported again even
	 * when an earlier finding for it was ignored.
	 *
	 * @param string               $code   Message code, see Messages.
	 * @param string               $where  File path, or type:id for something in the database.
	 * @param array<string, mixed> $data   Values for the message. The keys line, text and severity have a fixed meaning.
	 * @param string               $detail Anything else that makes this finding different from another one in the same place.
	 * @return void
	 */
	public function add( string $code, string $where, array $data = array(), string $detail = '' ): void {
		$id    = md5( $code . '|' . $where . '|' . $detail );
		$count = $this->state['more'][ $code ]['kept'] ?? 0;
		if ( isset( $this->found[ $id ] ) ) {
			return;
		}
		if ( $count >= self::PER_CODE || count( $this->found ) >= self::TOTAL ) {
			$this->state['more'][ $code ]['left'] = ( $this->state['more'][ $code ]['left'] ?? 0 ) + 1;
			return;
		}
		$this->state['more'][ $code ]['kept'] = $count + 1;

		$this->found[ $id ] = array(
			'code'  => $code,
			'where' => $where,
			'data'  => $data,
		);
	}

	/**
	 * Records what a check could and could not look at.
	 *
	 * @param string            $id    Check identifier.
	 * @param string            $state checked, partly or not_checked.
	 * @param string            $note  Note code, see Messages::note().
	 * @param array<int, mixed> $data  Values for the note.
	 * @return void
	 */
	public function check( string $id, string $state, string $note = '', array $data = array() ): void {
		$this->state['checks'][ $id ] = array(
			'state' => $state,
			'note'  => $note,
			'data'  => $data,
		);
	}
}
