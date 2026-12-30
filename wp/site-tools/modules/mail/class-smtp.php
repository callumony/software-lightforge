<?php
/**
 * SMTP connection.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Mail;

defined( 'ABSPATH' ) || exit;

require_once ABSPATH . 'wp-includes/PHPMailer/Exception.php';
require_once ABSPATH . 'wp-includes/PHPMailer/SMTP.php';

/**
 * WordPress's own SMTP class, which also remembers at which step a conversation failed and why.
 *
 * This file is loaded only when a connection is about to be made.
 */
final class Smtp extends \PHPMailer\PHPMailer\SMTP {

	/**
	 * First failure.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $failure = null;

	/**
	 * Messages from PHP since the last step began.
	 *
	 * @var string[]
	 */
	private array $warnings = array();

	/**
	 * Why no connection may be made.
	 *
	 * @var string
	 */
	private string $refusal = '';

	/**
	 * Time at which the current step began.
	 *
	 * @var float
	 */
	private float $began = 0.0;

	/**
	 * First answer in the current step.
	 *
	 * @var string|null
	 */
	private ?string $answer = null;

	/**
	 * Makes every connection attempt fail without contacting the server.
	 *
	 * @param string $reason What the owner has to fix.
	 * @return void
	 */
	public function refuse( string $reason ): void {
		$this->refusal = $reason;
	}

	/**
	 * What went wrong first.
	 *
	 * @return array<string, mixed>|null Keys: step, code, status, text, reply, opened, silent, dropped, methods, warnings,
	 *                                   refusal.
	 */
	public function failure(): ?array {
		return $this->failure;
	}

	/**
	 * Marks the start of a step.
	 *
	 * @return void
	 */
	private function begin(): void {
		$this->warnings = array();
		$this->answer   = null;
		$this->began    = microtime( true );
	}

	/**
	 * Remembers the details when a step has failed.
	 *
	 * @param string $step  Step.
	 * @param bool   $ok    Result of the step.
	 * @param int    $limit Seconds the server had to answer.
	 * @return bool The same result.
	 */
	private function note( string $step, bool $ok, int $limit = 0 ): bool {
		if ( $ok || null !== $this->failure ) {
			return $ok;
		}
		$error         = $this->getError();
		$methods       = $this->getServerExtList() ? $this->getServerExt( 'AUTH' ) : null;
		$this->failure = array(
			'step'     => $step,
			'code'     => (int) $error['smtp_code'],
			'status'   => (string) $error['smtp_code_ex'],
			'text'     => (string) $error['detail'],
			// After a refused greeting PHPMailer says goodbye, so its last reply is no longer the refusal.
			'reply'    => 'connect' === $step ? (string) $this->answer : (string) $this->getLastReply(),
			// PHPMailer reports an error before the connection exists, and none when only the greeting was wrong.
			'opened'   => 'connect' !== $step || '' === (string) $error['error'],
			'silent'   => microtime( true ) - $this->began >= max( 1, $limit ? $limit : (int) $this->{'Timelimit'} ) - 0.5,
			'methods'  => is_array( $methods ) ? $methods : array(),
			'warnings' => $this->warnings,
			'refusal'  => $this->refusal,
			'dropped'  => ! $this->connected(),
		);
		return false;
	}

	/**
	 * Opens the connection.
	 *
	 * @param string   $host    Host, with ssl:// in front for a connection that is encrypted from the start.
	 * @param int|null $port    Port.
	 * @param int      $timeout Seconds.
	 * @param array    $options Connection options.
	 * @return bool
	 */
	public function connect( $host, $port = null, $timeout = 30, $options = array() ) {
		$this->begin();
		$this->failure = null;
		return $this->note( 'connect', '' === $this->refusal && parent::connect( $host, $port, $timeout, $options ), (int) min( $timeout, $this->{'Timelimit'} ) );
	}

	/**
	 * Introduces this site to the server.
	 *
	 * @phpstan-impure
	 *
	 * @param string $host Name of this site.
	 * @return bool
	 */
	public function hello( $host = '' ) {
		$this->begin();
		return $this->note( 'hello', parent::hello( $host ) );
	}

	/**
	 * Switches the connection to encryption.
	 *
	 * @return bool
	 */
	public function startTLS() {
		$this->begin();
		return $this->note( 'encryption', parent::startTLS() );
	}

	/**
	 * Signs in.
	 *
	 * @param string      $username User name.
	 * @param string      $password Password.
	 * @param string|null $authtype Method, or null to choose one.
	 * @param mixed       $oauth    Not used.
	 * @return bool
	 */
	public function authenticate( $username, $password, $authtype = null, $oauth = null ) {
		$this->begin();
		return $this->note( 'signin', (bool) parent::authenticate( $username, $password, $authtype, $oauth ) );
	}

	/**
	 * Names the sender.
	 *
	 * @param string $from Address.
	 * @return bool
	 */
	public function mail( $from ) {
		$this->begin();
		return $this->note( 'sender', parent::mail( $from ) );
	}

	/**
	 * Names a recipient.
	 *
	 * @param string $address Address.
	 * @param string $dsn     Kinds of delivery report.
	 * @return bool
	 */
	public function recipient( $address, $dsn = '' ) {
		$this->begin();
		return $this->note( 'recipient', parent::recipient( $address, $dsn ) );
	}

	/**
	 * Sends the message.
	 *
	 * @param string $msg_data Message.
	 * @return bool
	 */
	public function data( $msg_data ) {
		$this->begin();
		return $this->note( 'message', parent::data( $msg_data ) );
	}

	/**
	 * Reads an answer and remembers the first one of each step.
	 *
	 * @return string
	 */
	protected function get_lines() {
		$lines        = (string) parent::get_lines();
		$this->answer = $this->answer ?? $lines;
		return $lines;
	}

	/**
	 * Collects messages from PHP. PHPMailer keeps only the last one, which rarely names the cause.
	 *
	 * @param int    $errno   Error number.
	 * @param string $errmsg  Message.
	 * @param string $errfile File.
	 * @param int    $errline Line.
	 * @return void
	 */
	protected function errorHandler( $errno, $errmsg, $errfile = '', $errline = 0 ) {
		$this->warnings[] = (string) $errmsg;
		parent::errorHandler( $errno, $errmsg, $errfile, $errline );
	}
}
