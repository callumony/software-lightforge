<?php
/**
 * Checks that only a person can do.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Accessibility;

defined( 'ABSPATH' ) || exit;

/**
 * The list of checks by hand for WCAG 2.2 level AA, and what people have found.
 */
final class Manual {

	private const OPTION = 'lfst_accessibility_manual';

	/** States of a check. */
	public const STATES = array( 'open', 'pass', 'fail', 'none' );

	/**
	 * The checks.
	 *
	 * @return array<string, array{group: string, title: string, how: string, rule: string, limit: string}> rule names the WCAG criteria. limit describes a failure in the accessibility statement.
	 */
	public static function items(): array {
		$groups = array(
			'keyboard' => __( 'Keyboard', 'liteforge-site-tools' ),
			'text'     => __( 'Text and pictures', 'liteforge-site-tools' ),
			'media'    => __( 'Video, sound and movement', 'liteforge-site-tools' ),
			'size'     => __( 'Size and colour', 'liteforge-site-tools' ),
			'forms'    => __( 'Forms and accounts', 'liteforge-site-tools' ),
			'site'     => __( 'The site as a whole', 'liteforge-site-tools' ),
		);
		$list   = array(
			'keyboard'       => array( 'keyboard', __( 'Everything works with only the keyboard', 'liteforge-site-tools' ), __( 'Put the mouse away. Use Tab and Shift+Tab to move, Enter to follow links, Space to press buttons, arrow keys inside menus and Escape to close. Open every menu, pop-up, slider and form. You must be able to use each one and to leave it again.', 'liteforge-site-tools' ), '2.1.1, 2.1.2', __( 'Some parts cannot be used with only a keyboard.', 'liteforge-site-tools' ) ),
			'focus-order'    => array( 'keyboard', __( 'The Tab key follows the order of the page', 'liteforge-site-tools' ), __( 'Press Tab from the top of the page to the bottom. The selection must move in the order you would read. When a pop-up opens, the selection must move into it, and back to the button when it closes.', 'liteforge-site-tools' ), '2.4.3', __( 'The order in which the keyboard reaches some parts is not logical.', 'liteforge-site-tools' ) ),
			'focus-visible'  => array( 'keyboard', __( 'You can always see where you are', 'liteforge-site-tools' ), __( 'Press Tab through the page. Each selected link, button and field must show a clear outline or change, and must not be covered by a fixed header, a cookie notice or a chat button.', 'liteforge-site-tools' ), '2.4.7, 2.4.11', __( 'It is not always visible which link or button is selected when using a keyboard.', 'liteforge-site-tools' ) ),
			'skip-link'      => array( 'keyboard', __( 'You can jump past the menu', 'liteforge-site-tools' ), __( 'Load a page and press Tab once. A link such as “Skip to content” must appear. Press Enter, then Tab: the next selected link must be in the content.', 'liteforge-site-tools' ), '2.4.1', __( 'There is no working way to skip the menu with a keyboard.', 'liteforge-site-tools' ) ),
			'alt-quality'    => array( 'text', __( 'Descriptions of pictures make sense', 'liteforge-site-tools' ), __( 'Read the alternative text of each picture. It must say what the picture tells in this place, not a file name and not “image of”. For a chart, the numbers must also be in the text. Decoration must have an empty description.', 'liteforge-site-tools' ), '1.1.1', __( 'Some descriptions of pictures are missing details or are unclear.', 'liteforge-site-tools' ) ),
			'images-of-text' => array( 'text', __( 'Text is real text, not a picture', 'liteforge-site-tools' ), __( 'Look for posters, banners and quotes saved as pictures. Try to select the words with the mouse. If you cannot, type them as text. Logos are allowed.', 'liteforge-site-tools' ), '1.4.5', __( 'Some text is shown as a picture.', 'liteforge-site-tools' ) ),
			'headings'       => array( 'text', __( 'Headings describe the page', 'liteforge-site-tools' ), __( 'In the editor, open Document Overview, Outline. Reading only the headings must tell you what the page is about. Text that looks like a heading must be a Heading block, and normal text must not be one.', 'liteforge-site-tools' ), '1.3.1, 2.4.6', __( 'Headings on some pages do not describe the structure of the page.', 'liteforge-site-tools' ) ),
			'link-text'      => array( 'text', __( 'Links say where they go', 'liteforge-site-tools' ), __( 'Read each link with the sentence around it. You must know what opens. Replace “click here” and “read more” by the name of the target.', 'liteforge-site-tools' ), '2.4.4', __( 'Some links do not say clearly where they lead.', 'liteforge-site-tools' ) ),
			'plain-language' => array( 'text', __( 'The text is easy to understand', 'liteforge-site-tools' ), __( 'Ask somebody who does not know your work to read the main pages and to say what they should do next. Use short sentences and common words, and explain abbreviations. WCAG level AA does not demand this, but many people need it.', 'liteforge-site-tools' ), '', __( 'Some texts are hard to understand.', 'liteforge-site-tools' ) ),
			'reading-order'  => array( 'text', __( 'The content makes sense when read aloud', 'liteforge-site-tools' ), __( 'Listen to a page with a screen reader: Narrator (Windows logo key + Ctrl + Enter), VoiceOver on a Mac (Cmd + F5) or TalkBack on Android. Everything important must be read, in a sensible order. Messages that appear, such as “Added to cart”, must be read too.', 'liteforge-site-tools' ), '1.3.2, 4.1.2, 4.1.3', __( 'Some parts are not read correctly by a screen reader.', 'liteforge-site-tools' ) ),
			'instructions'   => array( 'text', __( 'Instructions do not depend on sight or hearing', 'liteforge-site-tools' ), __( 'Look for phrases such as “use the round button on the right” or “start after the tone”. Add the name of the button or another description.', 'liteforge-site-tools' ), '1.3.3', __( 'Some instructions depend on seeing or hearing the page.', 'liteforge-site-tools' ) ),
			'languages'      => array( 'text', __( 'Text in another language is marked', 'liteforge-site-tools' ), __( 'Find sentences in another language. In the editor, select them, open the arrow menu in the toolbar, choose Language and enter its code. Names and common foreign words need no mark.', 'liteforge-site-tools' ), '3.1.2', __( 'Some text in other languages is not marked as such.', 'liteforge-site-tools' ) ),
			'documents'      => array( 'text', __( 'PDF and Word files can be read by everyone', 'liteforge-site-tools' ), __( 'Open each file. You must be able to select the text, and it needs headings, picture descriptions and a title. In Word, use Review, Check Accessibility. A scanned page fails. If a file cannot be fixed, put its content on a page.', 'liteforge-site-tools' ), '1.1.1, 1.3.1', __( 'Some files for download cannot be read by assistive technology.', 'liteforge-site-tools' ) ),
			'captions'       => array( 'media', __( 'Videos have correct captions', 'liteforge-site-tools' ), __( 'Play each video without sound. Captions must show everything that is said, who says it and important sounds. Correct automatic captions by hand. Live video with sound needs live captions.', 'liteforge-site-tools' ), '1.2.2, 1.2.4', __( 'Some videos have no captions or captions with mistakes.', 'liteforge-site-tools' ) ),
			'description'    => array( 'media', __( 'Videos can be followed without seeing them', 'liteforge-site-tools' ), __( 'Listen to each video without looking. If you miss something important, add a version in which a voice describes it.', 'liteforge-site-tools' ), '1.2.3, 1.2.5', __( 'Some videos show information that is not spoken.', 'liteforge-site-tools' ) ),
			'transcripts'    => array( 'media', __( 'Sound recordings have a written version', 'liteforge-site-tools' ), __( 'For each podcast or recording, look for the full text on the same page or behind a link next to it. A video without sound needs a text or a spoken description.', 'liteforge-site-tools' ), '1.2.1', __( 'Some recordings have no written version.', 'liteforge-site-tools' ) ),
			'moving'         => array( 'media', __( 'Movement can be stopped', 'liteforge-site-tools' ), __( 'Look for sliders, background videos and animations that start by themselves and last longer than five seconds. Each needs a visible button to pause it. Nothing may flash more than three times in a second.', 'liteforge-site-tools' ), '2.2.2, 2.3.1', __( 'Some moving content cannot be paused.', 'liteforge-site-tools' ) ),
			'zoom-400'       => array( 'size', __( 'The page works at 400% zoom', 'liteforge-site-tools' ), __( 'Make the browser window 1280 pixels wide and press Ctrl and + (Cmd and + on a Mac) until it says 400%. Text must run in one column. You must not have to scroll sideways, except in tables and maps, and nothing may be cut off or covered.', 'liteforge-site-tools' ), '1.4.4, 1.4.10', __( 'Some content is cut off or needs sideways scrolling at high zoom.', 'liteforge-site-tools' ) ),
			'text-spacing'   => array( 'size', __( 'Wider text spacing fits', 'liteforge-site-tools' ), __( 'Install a “text spacing” bookmarklet or browser extension and switch it on. No text may be cut off or overlap.', 'liteforge-site-tools' ), '1.4.12', __( 'Some text is cut off when the spacing is increased.', 'liteforge-site-tools' ) ),
			'orientation'    => array( 'size', __( 'The site works with the phone upright and sideways', 'liteforge-site-tools' ), __( 'Open the site on a phone and turn it. All content must stay available both ways.', 'liteforge-site-tools' ), '1.3.4', __( 'Some content only works in one position of the screen.', 'liteforge-site-tools' ) ),
			'colour-only'    => array( 'size', __( 'Colour is never the only sign', 'liteforge-site-tools' ), __( 'Look at charts, error messages, required fields and the current menu item. Imagine the page in black and white. If the meaning is lost, add text, an icon or an underline.', 'liteforge-site-tools' ), '1.4.1', __( 'Some information is given only by colour.', 'liteforge-site-tools' ) ),
			'icon-contrast'  => array( 'size', __( 'Icons, field borders and text on pictures stand out', 'liteforge-site-tools' ), __( 'Check icons, borders of form fields and lines in charts with a contrast tool: they need at least 3 to 1 against what is next to them. Text on a picture needs 4.5 to 1 at its weakest spot, also when the picture is cropped on a phone.', 'liteforge-site-tools' ), '1.4.3, 1.4.11', __( 'Some icons, borders or texts on pictures do not stand out enough.', 'liteforge-site-tools' ) ),
			'hover'          => array( 'size', __( 'Pop-up hints stay readable', 'liteforge-site-tools' ), __( 'Point at things that show extra text or a submenu. You must be able to move the mouse onto the extra text without losing it, and to close it with Escape. It must also appear with the Tab key.', 'liteforge-site-tools' ), '1.4.13', __( 'Some hints that appear on pointing disappear too soon.', 'liteforge-site-tools' ) ),
			'gestures'       => array( 'size', __( 'Dragging and swiping are not required', 'liteforge-site-tools' ), __( 'Look for sliders, maps and lists that you drag or swipe. Each needs buttons that do the same with single taps.', 'liteforge-site-tools' ), '2.5.1, 2.5.2, 2.5.7', __( 'Some parts need dragging or swiping.', 'liteforge-site-tools' ) ),
			'form-errors'    => array( 'forms', __( 'Forms explain mistakes', 'liteforge-site-tools' ), __( 'Send each form empty, and then with a wrong email address. A message in text must say which field is wrong and how to correct it, and what you typed must still be there.', 'liteforge-site-tools' ), '3.3.1, 3.3.3', __( 'Some forms do not explain mistakes clearly.', 'liteforge-site-tools' ) ),
			'form-help'      => array( 'forms', __( 'Forms say what is needed', 'liteforge-site-tools' ), __( 'Each field needs a visible label that stays while typing. Required fields must be marked, and formats such as dates must be explained before the field. Nothing may open or be sent just because you select a field.', 'liteforge-site-tools' ), '3.2.1, 3.2.2, 3.3.2', __( 'Some forms do not say clearly what is needed.', 'liteforge-site-tools' ) ),
			'form-repeat'    => array( 'forms', __( 'Nobody has to type the same thing twice or lose an order', 'liteforge-site-tools' ), __( 'In forms with several steps, information given earlier must be filled in or offered again. Before a purchase, a contract or a change of data, the visitor must be able to check and correct it.', 'liteforge-site-tools' ), '3.3.4, 3.3.7', __( 'Some forms ask for the same information twice or cannot be checked before sending.', 'liteforge-site-tools' ) ),
			'login'          => array( 'forms', __( 'Signing in needs no puzzle', 'liteforge-site-tools' ), __( 'If visitors sign in, pasting the password and using a password manager must work. A puzzle needs another way in, such as a link by email.', 'liteforge-site-tools' ), '3.3.8', __( 'Signing in needs a puzzle or a memory test.', 'liteforge-site-tools' ) ),
			'time-limits'    => array( 'forms', __( 'There is enough time', 'liteforge-site-tools' ), __( 'Look for bookings, carts or sessions that end after a while. The visitor must be warned and be able to get more time.', 'liteforge-site-tools' ), '2.2.1', __( 'Some steps have a time limit that cannot be extended.', 'liteforge-site-tools' ) ),
			'consistent'     => array( 'site', __( 'Menus and help are in the same place on every page', 'liteforge-site-tools' ), __( 'Open several pages. The menu, the search and the way to get help must be in the same order everywhere, and buttons that do the same must have the same name.', 'liteforge-site-tools' ), '3.2.3, 3.2.4, 3.2.6', __( 'Menus or help are not in the same place on every page.', 'liteforge-site-tools' ) ),
			'find-pages'     => array( 'site', __( 'Pages can be found in more than one way', 'liteforge-site-tools' ), __( 'Besides the menu, there must be another way to reach pages, such as a search, a list of all pages or links between related pages.', 'liteforge-site-tools' ), '2.4.5', __( 'Some pages can only be found in one way.', 'liteforge-site-tools' ) ),
			'other-services' => array( 'site', __( 'Services of others can be used by everyone', 'liteforge-site-tools' ), __( 'Try embedded maps, booking tools, chat windows and shops with only the keyboard and at 400% zoom. You offer them, so visitors will ask you. Where one fails, give another way, such as a phone number.', 'liteforge-site-tools' ), '', __( 'Some services of other companies on this site are not accessible.', 'liteforge-site-tools' ) ),
		);
		$items  = array();
		foreach ( $list as $id => list( $group, $title, $how, $rule, $limit ) ) {
			$group        = $groups[ $group ];
			$items[ $id ] = compact( 'group', 'title', 'how', 'rule', 'limit' );
		}
		return $items;
	}

	/**
	 * What people have recorded.
	 *
	 * @return array<string, array{state: string, note: string, user: int, time: int}>
	 */
	private static function records(): array {
		$stored = get_option( self::OPTION );
		return is_array( $stored ) ? array_intersect_key( $stored, self::items() ) : array();
	}

	/**
	 * The list for the screen.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function describe(): array {
		$records = self::records();
		$items   = array();
		foreach ( self::items() as $id => $item ) {
			$record = $records[ $id ] ?? array(
				'state' => 'open',
				'note'  => '',
				'user'  => 0,
				'time'  => 0,
			);
			$user    = $record['user'] ? get_userdata( $record['user'] ) : false;
			$items[] = array(
				'id'    => $id,
				'group' => $item['group'],
				'title' => $item['title'],
				'how'   => $item['how'],
				'rule'  => $item['rule'],
				'state' => $record['state'],
				'note'  => $record['note'],
				'who'   => $record['time'] ? ( $user ? $user->display_name : __( 'Somebody whose account was deleted', 'liteforge-site-tools' ) ) : '',
				'when'  => $record['time'] ? Pages::date( $record['time'] ) : '',
			);
		}
		return $items;
	}

	/**
	 * Records the result of one check.
	 *
	 * @param string $id    Check.
	 * @param string $state One of STATES.
	 * @param string $note  Note.
	 * @return void
	 */
	public static function record( string $id, string $state, string $note ): void {
		$records        = self::records();
		$records[ $id ] = array(
			'state' => $state,
			'note'  => $note,
			'user'  => get_current_user_id(),
			'time'  => time(),
		);
		update_option( self::OPTION, $records, false );
	}

	/**
	 * Numbers for the overview and the statement.
	 *
	 * @return array{total: int, done: int, limits: string[]} limits describes the failures.
	 */
	public static function summary(): array {
		$items = self::items();
		$done  = array_filter( self::records(), static fn( array $record ): bool => 'open' !== $record['state'] );
		$fails = array_filter( $done, static fn( array $record ): bool => 'fail' === $record['state'] );
		return array(
			'total'  => count( $items ),
			'done'   => count( $done ),
			'limits' => array_values( array_column( array_intersect_key( $items, $fails ), 'limit' ) ),
		);
	}
}
