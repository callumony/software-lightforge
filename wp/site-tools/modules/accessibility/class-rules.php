<?php
/**
 * Explanations of the checks.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Accessibility;

defined( 'ABSPATH' ) || exit;

/**
 * Says in plain words what each check of axe-core means, who the problem affects and how to fix it in the editor.
 */
final class Rules {

	/** Rule of this module for content of other sites, which the checker cannot open. */
	public const EMBED = 'lfst-embed';

	/**
	 * Explanation of one rule.
	 *
	 * @param string $rule Rule.
	 * @param string $help Short English text of axe-core, for a rule that is not described here.
	 * @return array{title: string, who: string, fix: string}
	 */
	public static function get( string $rule, string $help = '' ): array {
		list( $title, $who, $fix ) = self::all()[ $rule ] ?? array( '' === $help ? $rule : $help, self::reader(), self::code() );
		return compact( 'title', 'who', 'fix' );
	}

	/**
	 * Who is affected when something has no name or a wrong role.
	 *
	 * @return string
	 */
	private static function reader(): string {
		return __( 'People who use a screen reader, which reads the page aloud, and people who control the page by voice.', 'liteforge-site-tools' );
	}

	/**
	 * How to deal with a mistake in the code of a block or plugin.
	 *
	 * @return string
	 */
	private static function code(): string {
		return __( 'This comes from the code of a block, plugin or theme, not from your text. Update it first. If the problem stays, send this result to its maker, or use another block. If you pasted the code yourself, correct it there.', 'liteforge-site-tools' );
	}

	/**
	 * All explanations: title, who is affected and how to fix it. Titles are also used in the accessibility statement.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	private static function all(): array {
		$reader = self::reader();
		$code   = self::code();
		$blind  = __( 'People who cannot see the picture and use a screen reader, and everyone when the picture does not load.', 'liteforge-site-tools' );
		$sight  = __( 'People with low vision or colour blindness, older people, and anyone reading in bright light.', 'liteforge-site-tools' );
		$keys   = __( 'People who use a keyboard or a switch instead of a mouse.', 'liteforge-site-tools' );
		$lists  = __( 'People who use a screen reader. It tells them how many items a list has and where they are in it.', 'liteforge-site-tools' );
		$tables = __( 'People who use a screen reader. It reads the headings of a table with each cell.', 'liteforge-site-tools' );
		$speech = __( 'People who use a screen reader. It chooses its voice and pronunciation by the language.', 'liteforge-site-tools' );
		$forms  = __( 'People who use a screen reader or voice control, and people who lose track of what a field is for.', 'liteforge-site-tools' );
		$names  = __( 'Select the block and give the control a label. If the block has no setting for a label, update the block or plugin, tell its maker, or use another block.', 'liteforge-site-tools' );
		$aria   = __( 'Code that gives assistive technology wrong information', 'liteforge-site-tools' );

		return array(
			'image-alt'                   => array(
				__( 'Pictures without a text description', 'liteforge-site-tools' ),
				$blind,
				__( 'Select the picture and fill in “Alternative text” in the sidebar. Say what matters about the picture in this place. If it is only decoration, choose the option for decorative pictures or leave the field empty, as the block explains.', 'liteforge-site-tools' ),
			),
			'input-image-alt'             => array( __( 'Picture buttons without a text description', 'liteforge-site-tools' ), $blind, $names ),
			'area-alt'                    => array( __( 'Clickable areas of a picture without a name', 'liteforge-site-tools' ), $blind, __( 'Replace the picture with clickable areas by a picture and a normal list of links.', 'liteforge-site-tools' ) ),
			'role-img-alt'                => array( __( 'Graphics without a text description', 'liteforge-site-tools' ), $blind, $names ),
			'svg-img-alt'                 => array( __( 'Drawings or icons without a text description', 'liteforge-site-tools' ), $blind, $names ),
			'object-alt'                  => array( __( 'Embedded files without a text description', 'liteforge-site-tools' ), $blind, __( 'Use the File block, or add a normal link to the file with a clear name.', 'liteforge-site-tools' ) ),
			'color-contrast'              => array(
				__( 'Text that is hard to read against its background', 'liteforge-site-tools' ),
				$sight,
				__( 'Select the block and choose a darker or lighter text or background colour in the sidebar. The editor warns when a pair is still too weak. When many pages have the same problem, change the colour once under Appearance, Editor, Styles.', 'liteforge-site-tools' ),
			),
			'link-in-text-block'          => array( __( 'Links in text that only differ by colour', 'liteforge-site-tools' ), $sight, __( 'Underline links in text. For the whole site, open Appearance, Editor, Styles, Typography, Links and choose the underline.', 'liteforge-site-tools' ) ),
			'link-name'                   => array(
				__( 'Links without a name', 'liteforge-site-tools' ),
				$reader,
				__( 'Add text to the link that says where it goes. For a linked picture, describe the target in the alternative text. For an icon, fill in the label of the icon block. Delete links that are empty.', 'liteforge-site-tools' ),
			),
			'button-name'                 => array( __( 'Buttons without a name', 'liteforge-site-tools' ), $reader, $names ),
			'input-button-name'           => array( __( 'Form buttons without a name', 'liteforge-site-tools' ), $reader, $names ),
			'summary-name'                => array( __( 'Fold-out sections without a title', 'liteforge-site-tools' ), $reader, __( 'Select the Details block and type a title in its first line.', 'liteforge-site-tools' ) ),
			'label'                       => array( __( 'Form fields without a label', 'liteforge-site-tools' ), $forms, __( 'Select the field in the form and fill in its label. A grey example inside the field is not enough, because it disappears while typing.', 'liteforge-site-tools' ) ),
			'select-name'                 => array( __( 'Choice lists without a label', 'liteforge-site-tools' ), $forms, __( 'Select the list in the form and fill in its label.', 'liteforge-site-tools' ) ),
			'form-field-multiple-labels'  => array( __( 'Form fields with more than one label', 'liteforge-site-tools' ), $forms, __( 'Give the field one label. Move extra explanations into the help text of the field.', 'liteforge-site-tools' ) ),
			'autocomplete-valid'          => array( __( 'Form fields with a wrong hint for automatic filling', 'liteforge-site-tools' ), __( 'People who rely on the browser to fill in their name or address, for example because typing or remembering is hard.', 'liteforge-site-tools' ), $code ),
			'label-content-name-mismatch' => array( __( 'Controls whose spoken name differs from the text on them', 'liteforge-site-tools' ), __( 'People who control the page by voice. They say the words they see, and nothing happens.', 'liteforge-site-tools' ), __( 'If the block has a separate label for screen readers, clear it or begin it with the visible words. Otherwise update the block or tell its maker.', 'liteforge-site-tools' ) ),
			'frame-title'                 => array( __( 'Embedded content without a title', 'liteforge-site-tools' ), $reader, __( 'Use the block made for this service, such as YouTube or Maps, which adds a title. In pasted code, add a title that says what the embedded content is.', 'liteforge-site-tools' ) ),
			'frame-title-unique'          => array( __( 'Different embedded content with the same title', 'liteforge-site-tools' ), $reader, __( 'Give each embedded map, video or form its own title in its block or code.', 'liteforge-site-tools' ) ),
			'frame-focusable-content'     => array( __( 'Embedded content that cannot be reached with a keyboard', 'liteforge-site-tools' ), $keys, $code ),
			self::EMBED                   => array( __( 'Content from another page or site', 'liteforge-site-tools' ), __( 'Anyone who uses a keyboard, a screen reader or large text.', 'liteforge-site-tools' ), __( 'The checker does not look inside maps, videos and forms that are embedded. Try them with only the keyboard. Next to them, offer another way to get the same information, such as an address in text.', 'liteforge-site-tools' ) ),
			'video-caption'               => array( __( 'Videos without captions', 'liteforge-site-tools' ), __( 'People who are deaf or hard of hearing, and anyone watching without sound.', 'liteforge-site-tools' ), __( 'Select the Video block, choose “Text tracks” in the toolbar and add a captions file (.vtt). For videos on YouTube or Vimeo, add and correct the captions there.', 'liteforge-site-tools' ) ),
			'no-autoplay-audio'           => array( __( 'Sound that starts by itself', 'liteforge-site-tools' ), __( 'People who use a screen reader, because the sound covers its voice, and people who are easily distracted.', 'liteforge-site-tools' ), __( 'Select the Video or Audio block and switch off “Autoplay”, or switch on “Muted”.', 'liteforge-site-tools' ) ),
			'html-has-lang'               => array( __( 'The language of the page is not stated', 'liteforge-site-tools' ), $speech, __( 'Choose the language under Settings, General, Site Language. If it is already right, tell the maker of the theme.', 'liteforge-site-tools' ) ),
			'html-lang-valid'             => array( __( 'The language of the page is not a real language code', 'liteforge-site-tools' ), $speech, __( 'Choose the language under Settings, General, Site Language. A translation plugin can also cause this.', 'liteforge-site-tools' ) ),
			'html-xml-lang-mismatch'      => array( __( 'The page states two different languages', 'liteforge-site-tools' ), $speech, $code ),
			'valid-lang'                  => array( __( 'Text marked with an unknown language', 'liteforge-site-tools' ), $speech, __( 'Select the text, open the arrow menu in the toolbar, choose Language and enter a code such as en or es.', 'liteforge-site-tools' ) ),
			'document-title'              => array( __( 'Pages without a title', 'liteforge-site-tools' ), __( 'People who use a screen reader and anyone with many tabs open. The title is the first thing they get.', 'liteforge-site-tools' ), __( 'Give the page a title in the editor. If it has one, a plugin or the theme removes it.', 'liteforge-site-tools' ) ),
			'bypass'                      => array( __( 'No quick way past the menu to the content', 'liteforge-site-tools' ), $keys, __( 'Switch on “Add a link that skips to the content” under Fixes and display tools. In a block theme, also set the group around the content to “main” under Advanced, HTML element.', 'liteforge-site-tools' ) ),
			'meta-viewport'               => array( __( 'Zooming is blocked on phones', 'liteforge-site-tools' ), __( 'People with low vision who enlarge the page with two fingers.', 'liteforge-site-tools' ), $code ),
			'meta-refresh'                => array( __( 'Pages that reload or move on by themselves', 'liteforge-site-tools' ), __( 'People who need more time to read or who use a screen reader. They lose their place.', 'liteforge-site-tools' ), $code ),
			'avoid-inline-spacing'        => array( __( 'Text spacing that visitors cannot change', 'liteforge-site-tools' ), __( 'People with dyslexia or low vision who set wider spacing in their browser.', 'liteforge-site-tools' ), $code ),
			'target-size'                 => array( __( 'Links or buttons that are too small and close together', 'liteforge-site-tools' ), __( 'People with a tremor or limited hand control, and anyone using a phone.', 'liteforge-site-tools' ), __( 'Give the links or buttons more space: raise the block spacing, padding or text size in the sidebar. Each needs an area of at least 24 by 24 pixels.', 'liteforge-site-tools' ) ),
			'nested-interactive'          => array( __( 'Links or buttons inside each other', 'liteforge-site-tools' ), $reader, __( 'Take the link or button out of the other one, so that each stands alone. In a linked card, link only the title.', 'liteforge-site-tools' ) ),
			'scrollable-region-focusable' => array( __( 'Areas that scroll only with a mouse or finger', 'liteforge-site-tools' ), $keys, __( 'Remove the fixed height of the block so that everything shows without scrolling. For a wide table, use fewer columns. If the block has no such setting, tell its maker.', 'liteforge-site-tools' ) ),
			'server-side-image-map'       => array( __( 'Pictures that only work with a mouse click on the right spot', 'liteforge-site-tools' ), $keys, __( 'Replace the picture by a picture and a normal list of links.', 'liteforge-site-tools' ) ),
			'list'                        => array( __( 'Lists with other content between the items', 'liteforge-site-tools' ), $lists, __( 'Make the list again with the List block. Put other content before or after it.', 'liteforge-site-tools' ) ),
			'listitem'                    => array( __( 'List items outside a list', 'liteforge-site-tools' ), $lists, __( 'Make the list again with the List block. If a plugin draws this list, tell its maker.', 'liteforge-site-tools' ) ),
			'definition-list'             => array( __( 'Lists of terms that are put together wrongly', 'liteforge-site-tools' ), $lists, $code ),
			'dlitem'                      => array( __( 'Terms outside a list of terms', 'liteforge-site-tools' ), $lists, $code ),
			'td-headers-attr'             => array( __( 'Table cells linked to headings that do not exist', 'liteforge-site-tools' ), $tables, __( 'Make the table again with the Table block and switch on “Header section”.', 'liteforge-site-tools' ) ),
			'th-has-data-cells'           => array( __( 'Table headings without cells that belong to them', 'liteforge-site-tools' ), $tables, __( 'Make the table again with the Table block and switch on “Header section”. Do not use a table to place content side by side.', 'liteforge-site-tools' ) ),
			'blink'                       => array( __( 'Blinking text', 'liteforge-site-tools' ), __( 'People who are easily distracted or who read slowly.', 'liteforge-site-tools' ), __( 'Replace it by normal text in a Paragraph block.', 'liteforge-site-tools' ) ),
			'marquee'                     => array( __( 'Text that scrolls by', 'liteforge-site-tools' ), __( 'People who are easily distracted or who read slowly.', 'liteforge-site-tools' ), __( 'Replace it by normal text in a Paragraph block.', 'liteforge-site-tools' ) ),
			'aria-command-name'           => array( __( 'Links, buttons or menu items without a name', 'liteforge-site-tools' ), $reader, $names ),
			'aria-input-field-name'       => array( __( 'Special form fields without a label', 'liteforge-site-tools' ), $forms, $names ),
			'aria-toggle-field-name'      => array( __( 'Switches or tick boxes without a label', 'liteforge-site-tools' ), $forms, $names ),
			'aria-meter-name'             => array( __( 'Meters without a name', 'liteforge-site-tools' ), $reader, $names ),
			'aria-progressbar-name'       => array( __( 'Progress bars without a name', 'liteforge-site-tools' ), $reader, $names ),
			'aria-tab-name'               => array( __( 'Tabs without a name', 'liteforge-site-tools' ), $reader, __( 'Select the Tabs block and type a title for each tab.', 'liteforge-site-tools' ) ),
			'aria-tooltip-name'           => array( __( 'Tooltips without text', 'liteforge-site-tools' ), $reader, $names ),
			'aria-hidden-body'            => array( __( 'The whole page is hidden from screen readers', 'liteforge-site-tools' ), $reader, __( 'This often comes from a pop-up that did not close properly. Switch off pop-up plugins one at a time to find it, then update it or tell its maker.', 'liteforge-site-tools' ) ),
			'aria-hidden-focus'           => array( __( 'Links or buttons that are hidden from screen readers but can still be reached', 'liteforge-site-tools' ), __( 'People who use a screen reader. They land on something that is not announced.', 'liteforge-site-tools' ), $code ),
			'duplicate-id-aria'           => array( __( 'Labels that point to more than one element', 'liteforge-site-tools' ), $reader, __( 'This happens when the same form or code is on the page twice, or two blocks have the same “HTML anchor” under Advanced. Remove one, or change its anchor.', 'liteforge-site-tools' ) ),
			'aria-allowed-attr'           => array( $aria, $reader, $code ),
			'aria-braille-equivalent'     => array( $aria, $reader, $code ),
			'aria-conditional-attr'       => array( $aria, $reader, $code ),
			'aria-deprecated-role'        => array( $aria, $reader, $code ),
			'aria-prohibited-attr'        => array( $aria, $reader, $code ),
			'aria-required-attr'          => array( $aria, $reader, $code ),
			'aria-required-children'      => array( $aria, $reader, $code ),
			'aria-required-parent'        => array( $aria, $reader, $code ),
			'aria-roles'                  => array( $aria, $reader, $code ),
			'aria-valid-attr'             => array( $aria, $reader, $code ),
			'aria-valid-attr-value'       => array( $aria, $reader, $code ),
		);
	}

	/**
	 * Adds the explanation, the place and the links to stored findings.
	 *
	 * @param array[] $findings Findings from Results::get().
	 * @return array[]
	 */
	public static function explain( array $findings ): array {
		$places = array();
		return array_map(
			static function ( array $finding ) use ( &$places ): array {
				$finding += self::get( $finding['rule'], $finding['help'] );
				foreach ( $finding['items'] as $i => $item ) {
					$places[ $item['place'] ] ??= Pages::place( $item['place'] );
					$type = '' === $item['block'] ? null : \WP_Block_Type_Registry::get_instance()->get_registered( $item['block'] );
					$finding['items'][ $i ]['place'] = $places[ $item['place'] ];
					$finding['items'][ $i ]['block'] = $type ? (string) $type->title : '';
				}
				return $finding;
			},
			$findings
		);
	}
}
