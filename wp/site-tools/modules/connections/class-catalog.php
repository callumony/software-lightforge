<?php
/**
 * Supported platforms.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Describes each platform: what it is for, what to paste, where to find it and what a valid value looks like.
 */
final class Catalog {

	/**
	 * Tags that run in the visitor's browser.
	 *
	 * Keys of each entry: name, provider, category (consent category), what, data, where, url, check, note, example,
	 * pattern (valid identifier), find (finds the identifier in a pasted snippet), cookies, duration, target (title,
	 * example, pattern or choices of what a conversion is mapped to).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function tags(): array {
		static $tags = null;
		if ( null !== $tags && did_action( 'init' ) ) {
			return $tags;
		}
		$page = __( 'Pages visited with their full address, IP address, and browser and device details.', 'liteforge-site-tools' );
		$ad   = __( 'Pages visited with their full address, IP address, browser and device details, and the identifier of an ad that was clicked.', 'liteforge-site-tools' );
		$tags = array(
			'ga4'              => array(
				'name'     => 'Google Analytics 4',
				'provider' => 'Google',
				'category' => 'analytics',
				'what'     => __( 'Counts visits and shows which pages people use.', 'liteforge-site-tools' ),
				'data'     => $page,
				'where'    => __( 'In Google Analytics open Admin, Data streams, then your website. Copy the Measurement ID.', 'liteforge-site-tools' ),
				'url'      => 'https://analytics.google.com/',
				'check'    => __( 'Open your site, allow analytics, then look at Reports, Realtime in Google Analytics.', 'liteforge-site-tools' ),
				'note'     => '',
				'example'  => 'G-ABC1234567',
				'pattern'  => '/^G-[A-Z0-9]{6,12}$/D',
				'find'     => '/\b(G-[A-Z0-9]{6,12})\b/',
				'cookies'  => array( '_ga', '_ga_*' ),
				'duration' => __( 'Up to 2 years', 'liteforge-site-tools' ),
				'target'   => array(
					'title'   => __( 'Event name', 'liteforge-site-tools' ),
					'example' => 'generate_lead',
					'pattern' => '/^(?!(?:ga|google|firebase)_)[A-Za-z][A-Za-z0-9_]{0,39}$/D',
				),
			),
			'google_ads'       => array(
				'name'     => 'Google Ads',
				'provider' => 'Google',
				'category' => 'marketing',
				'what'     => __( 'Measures conversions from your ads and builds remarketing audiences.', 'liteforge-site-tools' ),
				'data'     => $ad,
				'where'    => __( 'In Google Ads open Goals, Conversions, Summary and choose a conversion action. Under Tag setup choose Use Google Tag Manager. It shows the conversion ID and the conversion label.', 'liteforge-site-tools' ),
				'url'      => 'https://ads.google.com/',
				'check'    => __( 'Google Ads shows the status of each conversion action under Goals, Conversions. It can take a day to change.', 'liteforge-site-tools' ),
				'note'     => __( 'Leave enhanced conversions off in Google Ads. That feature reads email addresses from the page.', 'liteforge-site-tools' ),
				'example'  => 'AW-123456789',
				'pattern'  => '/^AW-\d{8,13}$/D',
				'find'     => '/\b(AW-\d{8,13})\b/',
				'cookies'  => array( '_gcl_*' ),
				'duration' => __( 'Up to 90 days', 'liteforge-site-tools' ),
				'target'   => array(
					'title'   => __( 'Conversion label', 'liteforge-site-tools' ),
					'example' => 'AbC-D_efG-h12_34-567',
					'pattern' => '/^[A-Za-z0-9_-]{10,40}$/D',
				),
			),
			'meta'             => array(
				'name'     => 'Meta Pixel',
				'provider' => 'Meta',
				'category' => 'marketing',
				'what'     => __( 'Measures Facebook and Instagram ads and builds audiences from your visitors.', 'liteforge-site-tools' ),
				'data'     => $ad,
				'where'    => __( 'In Meta Events Manager choose your dataset, then Settings. Copy the dataset ID, which is also the pixel ID.', 'liteforge-site-tools' ),
				'url'      => 'https://business.facebook.com/events_manager',
				'check'    => __( 'Use Test events in Meta Events Manager.', 'liteforge-site-tools' ),
				'note'     => __( 'Automatic button and page data is switched off here. Also leave automatic advanced matching off in Events Manager, because it reads form fields.', 'liteforge-site-tools' ),
				'example'  => '123456789012345',
				'pattern'  => '/^\d{10,20}$/D',
				'find'     => '/fbq\(\s*[\'"]init[\'"]\s*,\s*[\'"](\d{10,20})[\'"]/',
				'cookies'  => array( '_fbp', '_fbc' ),
				'duration' => __( 'Up to 90 days', 'liteforge-site-tools' ),
				'target'   => array(
					'title'   => __( 'Event', 'liteforge-site-tools' ),
					'choices' => array( 'Lead', 'Contact', 'CompleteRegistration', 'Schedule', 'SubmitApplication', 'Subscribe', 'ViewContent' ),
				),
			),
			'microsoft_ads'    => array(
				'name'     => 'Microsoft Advertising',
				'provider' => 'Microsoft',
				'category' => 'marketing',
				'what'     => __( 'Measures conversions from Bing and other Microsoft ads, and builds remarketing lists (UET tag).', 'liteforge-site-tools' ),
				'data'     => $ad,
				'where'    => __( 'In Microsoft Advertising open Conversions, UET tag. Copy the tag ID.', 'liteforge-site-tools' ),
				'url'      => 'https://ads.microsoft.com/',
				'check'    => __( 'Microsoft Advertising shows the tag status in the same list. It can take a day to change.', 'liteforge-site-tools' ),
				'note'     => '',
				'example'  => '12345678',
				'pattern'  => '/^\d{5,12}$/D',
				'find'     => '/\bti\s*[:=]\s*[\'"]?(\d{5,12})/',
				'cookies'  => array( '_uetsid', '_uetvid', '_uetmsclkid' ),
				'duration' => __( 'Up to 13 months', 'liteforge-site-tools' ),
				'target'   => array(
					'title'   => __( 'Event action', 'liteforge-site-tools' ),
					'example' => 'contact_form',
					'pattern' => '/^[A-Za-z][A-Za-z0-9_-]{0,49}$/D',
				),
			),
			'clarity'          => array(
				'name'     => 'Microsoft Clarity',
				'provider' => 'Microsoft',
				'category' => 'analytics',
				'what'     => __( 'Records visits and draws heat maps, so you can see how people use a page.', 'liteforge-site-tools' ),
				'data'     => __( 'Page content as shown, clicks, scrolling and pointer movement, page addresses, IP address, and browser and device details.', 'liteforge-site-tools' ),
				'where'    => __( 'In Clarity open your project, then Settings, Overview. Copy the project ID.', 'liteforge-site-tools' ),
				'url'      => 'https://clarity.microsoft.com/',
				'check'    => __( 'Visit your site and allow analytics. The first recordings appear in Clarity within about two hours.', 'liteforge-site-tools' ),
				'note'     => __( 'Keep masking on in Clarity, so text typed into forms is not recorded.', 'liteforge-site-tools' ),
				'example'  => 'abcd1234ef',
				'pattern'  => '/^[a-z0-9]{8,12}$/D',
				'find'     => '#(?:clarity\.ms/tag/|"clarity",\s*"script",\s*")([a-z0-9]{8,12})\b#',
				'cookies'  => array( '_clck', '_clsk' ),
				'duration' => __( 'Up to 1 year', 'liteforge-site-tools' ),
				'target'   => array(
					'title'   => __( 'Event name', 'liteforge-site-tools' ),
					'example' => 'contact_form',
					'pattern' => '/^[A-Za-z][A-Za-z0-9_-]{0,49}$/D',
				),
			),
			'linkedin'         => array(
				'name'     => 'LinkedIn Insight Tag',
				'provider' => 'LinkedIn',
				'category' => 'marketing',
				'what'     => __( 'Measures LinkedIn ads and builds audiences from your visitors.', 'liteforge-site-tools' ),
				'data'     => $ad,
				'where'    => __( 'In Campaign Manager open Measure, Signals manager, Insight Tag. Open "I will use a tag manager" and copy the partner ID.', 'liteforge-site-tools' ),
				'url'      => 'https://www.linkedin.com/campaignmanager/',
				'check'    => __( 'The same screen in Campaign Manager lists your domain once the tag has been seen.', 'liteforge-site-tools' ),
				'note'     => '',
				'example'  => '1234567',
				'pattern'  => '/^\d{4,12}$/D',
				'find'     => '/_linkedin_partner_id\s*=\s*[\'"](\d{4,12})[\'"]/',
				'cookies'  => array( 'li_fat_id', 'ln_or' ),
				'duration' => __( 'Up to 30 days', 'liteforge-site-tools' ),
				'target'   => array(
					'title'   => __( 'Conversion ID', 'liteforge-site-tools' ),
					'example' => '1234567',
					'pattern' => '/^\d{4,12}$/D',
				),
			),
			'tiktok'           => array(
				'name'     => 'TikTok Pixel',
				'provider' => 'TikTok',
				'category' => 'marketing',
				'what'     => __( 'Measures TikTok ads and builds audiences from your visitors.', 'liteforge-site-tools' ),
				'data'     => $ad,
				'where'    => __( 'In TikTok Ads Manager open Tools, Events Manager and choose your web data source. Copy the pixel ID.', 'liteforge-site-tools' ),
				'url'      => 'https://ads.tiktok.com/',
				'check'    => __( 'Use Test events in TikTok Events Manager.', 'liteforge-site-tools' ),
				'note'     => __( 'Leave automatic advanced matching off in Events Manager, because it reads form fields.', 'liteforge-site-tools' ),
				'example'  => 'C4ABCDEFGHIJ12345678',
				'pattern'  => '/^[A-Z0-9]{18,24}$/D',
				'find'     => '/ttq\.load\(\s*[\'"]([A-Z0-9]{18,24})[\'"]/',
				'cookies'  => array( '_ttp', '_tt_enable_cookie', 'ttcsid*' ),
				'duration' => __( 'Up to 13 months', 'liteforge-site-tools' ),
				'target'   => array(
					'title'   => __( 'Event', 'liteforge-site-tools' ),
					'choices' => array( 'SubmitForm', 'Contact', 'Download', 'CompleteRegistration', 'Schedule', 'SubmitApplication', 'Subscribe', 'ViewContent' ),
				),
			),
			'pinterest'        => array(
				'name'     => 'Pinterest tag',
				'provider' => 'Pinterest',
				'category' => 'marketing',
				'what'     => __( 'Measures Pinterest ads and builds audiences from your visitors.', 'liteforge-site-tools' ),
				'data'     => $ad,
				'where'    => __( 'In Pinterest Ads Manager open Business, Conversions, then your Pinterest tag. Copy the tag ID.', 'liteforge-site-tools' ),
				'url'      => 'https://ads.pinterest.com/',
				'check'    => __( 'The Conversions screen in Pinterest shows when the tag was last seen.', 'liteforge-site-tools' ),
				'note'     => __( 'Leave automatic enhanced match off in Pinterest, because it reads form fields.', 'liteforge-site-tools' ),
				'example'  => '2612345678901',
				'pattern'  => '/^\d{10,16}$/D',
				'find'     => '/pintrk\(\s*[\'"]load[\'"]\s*,\s*[\'"](\d{10,16})[\'"]/',
				'cookies'  => array( '_pin_unauth', '_epik', '_derived_epik' ),
				'duration' => __( 'Up to 1 year', 'liteforge-site-tools' ),
				'target'   => array(
					'title'   => __( 'Event', 'liteforge-site-tools' ),
					'choices' => array( 'lead', 'signup', 'custom', 'pagevisit' ),
				),
			),
			'x'                => array(
				'name'     => 'X pixel',
				'provider' => 'X',
				'category' => 'marketing',
				'what'     => __( 'Measures ads on X and builds audiences from your visitors.', 'liteforge-site-tools' ),
				'data'     => $ad,
				'where'    => __( 'In X Ads Manager open Tools, Events Manager. Copy the pixel ID, and the event ID of each event you want to send.', 'liteforge-site-tools' ),
				'url'      => 'https://ads.x.com/',
				'check'    => __( 'Events Manager shows the status of the pixel and of each event.', 'liteforge-site-tools' ),
				'note'     => '',
				'example'  => 'o1abc',
				'pattern'  => '/^[a-z0-9]{4,10}$/D',
				'find'     => '/twq\(\s*[\'"](?:config|init)[\'"]\s*,\s*[\'"]([a-z0-9]{4,10})[\'"]/',
				'cookies'  => array( '_twclid' ),
				'duration' => __( 'Up to 30 days', 'liteforge-site-tools' ),
				'target'   => array(
					'title'   => __( 'Event ID', 'liteforge-site-tools' ),
					'example' => 'tw-o1abc-o2def',
					'pattern' => '/^tw-[a-z0-9]{4,10}-[a-z0-9]{4,10}$/D',
				),
			),
			'hubspot_tracking' => array(
				'name'     => 'HubSpot tracking code',
				'provider' => 'HubSpot',
				'category' => 'marketing',
				'what'     => __( 'Shows visits in HubSpot and links them to a contact once the person is known.', 'liteforge-site-tools' ),
				'data'     => $page,
				'where'    => __( 'In HubSpot open Settings, Tracking & Analytics, Tracking code. Paste the whole code here, because it also shows which HubSpot region you are in.', 'liteforge-site-tools' ),
				'url'      => 'https://app.hubspot.com/',
				'check'    => __( 'HubSpot shows on the Tracking code screen whether the code was found.', 'liteforge-site-tools' ),
				'note'     => __( 'Turn off the collection of forms that were not made in HubSpot, in HubSpot under Settings, Marketing, Forms. Otherwise the tracking code reads what people enter in the forms on this site.', 'liteforge-site-tools' ),
				'example'  => '12345678',
				'pattern'  => '/^(?:[a-z]{2}\d-)?\d{4,12}$/D',
				'find'     => '#js(-[a-z]{2}\d)?\.hs-scripts\.com/(\d{4,12})\.js#',
				'cookies'  => array( '__hstc', 'hubspotutk', '__hssc', '__hssrc' ),
				'duration' => __( 'Up to 6 months', 'liteforge-site-tools' ),
				'target'   => array(
					'title'   => __( 'Internal name of a custom event', 'liteforge-site-tools' ),
					'example' => 'pe12345678_contact_form',
					'pattern' => '/^pe\d{4,12}_[a-z][a-z0-9_]{0,99}$/D',
				),
			),
		);
		return $tags;
	}

	/**
	 * Site ownership tags. Keys of each entry: name, meta (name attribute), what, where, url, pattern, example.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function verifications(): array {
		$other = __( 'Confirms that you own this site.', 'liteforge-site-tools' );
		return array(
			'google'    => array(
				'name'    => 'Google Search Console',
				'meta'    => 'google-site-verification',
				'what'    => __( 'Confirms that you own this site, so you can see how it does in Google Search.', 'liteforge-site-tools' ),
				'where'   => __( 'In Search Console add a property of the type URL prefix, open HTML tag and copy the tag. Save it here first, then press Verify there.', 'liteforge-site-tools' ),
				'url'     => 'https://search.google.com/search-console',
				'pattern' => '/^[A-Za-z0-9_-]{20,100}={0,2}$/D',
				'example' => '<meta name="google-site-verification" content="…" />',
			),
			'bing'      => array(
				'name'    => 'Bing Webmaster Tools',
				'meta'    => 'msvalidate.01',
				'what'    => __( 'Confirms that you own this site, so you can see how it does in Bing.', 'liteforge-site-tools' ),
				'where'   => __( 'In Bing Webmaster Tools add your site, choose HTML meta tag and copy the tag. If the site is already in Search Console, you can import it there instead and need no tag.', 'liteforge-site-tools' ),
				'url'     => 'https://www.bing.com/webmasters',
				'pattern' => '/^[A-Fa-f0-9]{32}$/D',
				'example' => '<meta name="msvalidate.01" content="…" />',
			),
			'pinterest' => array(
				'name'    => 'Pinterest',
				'meta'    => 'p:domain_verify',
				'what'    => $other,
				'where'   => __( 'In Pinterest open Settings, Claimed accounts, choose Claim beside Websites, then Add HTML tag. Copy the tag.', 'liteforge-site-tools' ),
				'url'     => 'https://www.pinterest.com/settings/claim',
				'pattern' => '/^[a-f0-9]{32}$/D',
				'example' => '<meta name="p:domain_verify" content="…" />',
			),
			'meta'      => array(
				'name'    => 'Meta domain verification',
				'meta'    => 'facebook-domain-verification',
				'what'    => $other,
				'where'   => __( 'In Meta Business settings open Brand safety, Domains, choose your domain, then the meta tag option. Copy the tag.', 'liteforge-site-tools' ),
				'url'     => 'https://business.facebook.com/settings/owned-domains',
				'pattern' => '/^[a-z0-9]{20,64}$/D',
				'example' => '<meta name="facebook-domain-verification" content="…" />',
			),
			'yandex'    => array(
				'name'    => 'Yandex Webmaster',
				'meta'    => 'yandex-verification',
				'what'    => $other,
				'where'   => __( 'In Yandex Webmaster add your site, choose Meta tag and copy the tag.', 'liteforge-site-tools' ),
				'url'     => 'https://webmaster.yandex.com/',
				'pattern' => '/^[a-f0-9]{16}$/D',
				'example' => '<meta name="yandex-verification" content="…" />',
			),
		);
	}

	/**
	 * Services this server talks to. Keys of each entry: name, what, data, where, url, note, key (label of the key field,
	 * example).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function services(): array {
		$answers = __( 'The answers you map below, from people who agreed on the form. Nothing else.', 'liteforge-site-tools' );
		return array(
			'hubspot'   => array(
				'name'  => 'HubSpot contacts',
				'what'  => __( 'Saves people who send a form as contacts in HubSpot.', 'liteforge-site-tools' ),
				'data'  => $answers,
				'where' => __( 'In HubSpot open Development, Keys, Service keys and create a key with the scope crm.objects.contacts.write. The token of an older private app with that scope works too, but HubSpot stopped letting people create those in October 2026.', 'liteforge-site-tools' ),
				'url'   => 'https://app.hubspot.com/',
				'note'  => __( 'Anyone can type someone else’s email address into a form, so updates to existing contacts are not proof of who sent them.', 'liteforge-site-tools' ),
				'key'   => array(
					'label'   => __( 'Service key or private app token', 'liteforge-site-tools' ),
					'example' => 'pat-na1-…',
				),
			),
			'mailchimp' => array(
				'name'  => 'Mailchimp',
				'what'  => __( 'Adds people who send a form to a Mailchimp audience.', 'liteforge-site-tools' ),
				'data'  => $answers,
				'where' => __( 'In Mailchimp open your profile, Extras, API keys and create a key. It gives access to the whole account, so make one only for this site.', 'liteforge-site-tools' ),
				'url'   => 'https://admin.mailchimp.com/account/api/',
				'note'  => __( 'People who unsubscribed earlier stay unsubscribed.', 'liteforge-site-tools' ),
				'key'   => array(
					'label'   => __( 'API key', 'liteforge-site-tools' ),
					'example' => '…-us6',
				),
			),
			'brevo'     => array(
				'name'  => 'Brevo',
				'what'  => __( 'Adds people who send a form to a Brevo contact list.', 'liteforge-site-tools' ),
				'data'  => $answers,
				'where' => __( 'In Brevo open Settings, SMTP & API, API keys and create a key. An SMTP key does not work here.', 'liteforge-site-tools' ),
				'url'   => 'https://app.brevo.com/settings/keys/api',
				'note'  => __( 'If Brevo refuses a key that is correct, check whether your Brevo account only accepts known IP addresses and add the one of this server.', 'liteforge-site-tools' ),
				'key'   => array(
					'label'   => __( 'API key', 'liteforge-site-tools' ),
					'example' => 'xkeysib-…',
				),
			),
			'webhook'   => array(
				'name'  => 'Webhook',
				'what'  => __( 'Sends form messages to an address you choose, for example in Zapier, Make, n8n or your own software.', 'liteforge-site-tools' ),
				'data'  => __( 'The answers of the forms you choose below, the form identifier and the address of this site.', 'liteforge-site-tools' ),
				'where' => __( 'The other service gives you the address. Create a signing secret here and enter the same one there if it can check signatures.', 'liteforge-site-tools' ),
				'url'   => '',
				'note'  => __( 'Each message is JSON with the header X-Liteforge-Signature: t=<time>,v1=<signature>. The signature is the HMAC-SHA256, in hexadecimal, of the time, a dot and the raw body. Refuse messages with an old time.', 'liteforge-site-tools' ),
				'key'   => array(
					'label'   => __( 'Signing secret', 'liteforge-site-tools' ),
					'example' => '',
				),
			),
			'google'    => array(
				'name'  => 'Google Search Console and Analytics figures',
				'what'  => __( 'Shows clicks, impressions, sitemaps and visits on this screen. Read only.', 'liteforge-site-tools' ),
				'data'  => __( 'Nothing about your visitors. This server asks Google for figures when you open them.', 'liteforge-site-tools' ),
				'where' => __( '1. In Google Cloud create a project and turn on the Google Search Console API and the Google Analytics Data API. 2. Under IAM & Admin, Service accounts, create an account without roles, then add a key of the type JSON. 3. Paste the whole file here. 4. Add the email address of the account as a restricted user in Search Console and as a viewer in Google Analytics.', 'liteforge-site-tools' ),
				'url'   => 'https://console.cloud.google.com/iam-admin/serviceaccounts',
				'note'  => __( 'Some Google Workspace organizations do not allow service account keys. An administrator can change the policy iam.disableServiceAccountKeyCreation.', 'liteforge-site-tools' ),
				'key'   => array(
					'label'   => __( 'Content of the JSON key file', 'liteforge-site-tools' ),
					'example' => '{ "type": "service_account", … }',
				),
			),
		);
	}

	/**
	 * Things people ask for that a self-hosted site cannot do by itself.
	 *
	 * @return array<int, array{name: string, why: string}>
	 */
	public static function unavailable(): array {
		return array(
			array(
				'name' => __( 'Google Ads campaign figures', 'liteforge-site-tools' ),
				'why'  => __( 'Google asks for a developer token from a manager account, which you have to apply for. Use Google Ads itself. Conversions and remarketing work with the Google Ads tag above.', 'liteforge-site-tools' ),
			),
			array(
				'name' => __( 'Meta, TikTok and LinkedIn campaign figures or posting', 'liteforge-site-tools' ),
				'why'  => __( 'These need an app that is registered with, and usually reviewed by, each company. This site has no such app. Measuring ads works with the tags above.', 'liteforge-site-tools' ),
			),
			array(
				'name' => __( 'A "Sign in with Google" or "Connect HubSpot" button', 'liteforge-site-tools' ),
				'why'  => __( 'Such a button needs an app on a server run by the maker of the theme, which would then hold access to your account. Keys you create yourself stay on this site.', 'liteforge-site-tools' ),
			),
		);
	}

	/**
	 * Reads an identifier from what the owner pasted.
	 *
	 * @param string $platform Tag identifier.
	 * @param string $raw      Identifier or whole snippet.
	 * @return string|\WP_Error Clean identifier, or an empty string for empty input.
	 */
	public static function clean_tag( string $platform, string $raw ) {
		$tag   = self::tags()[ $platform ];
		$value = trim( $raw );
		if ( '' === $value ) {
			return '';
		}
		if ( preg_match( '/[<(\/]/', $value ) && preg_match( $tag['find'], $value, $match ) ) {
			// Only HubSpot has two parts: region and account.
			$value = isset( $match[2] ) ? ltrim( $match[1] . '-', '-' ) . $match[2] : $match[1];
		} elseif ( in_array( $platform, array( 'ga4', 'google_ads' ), true ) ) {
			$value = strtoupper( $value );
			$value = 'google_ads' === $platform && ctype_digit( $value ) ? 'AW-' . $value : $value;
		}
		if ( str_starts_with( $value, 'GTM-' ) ) {
			return self::invalid( __( 'That is a Google Tag Manager container. Enter it on the Google Tag Manager screen instead.', 'liteforge-site-tools' ) );
		}
		if ( ! preg_match( $tag['pattern'], $value ) ) {
			/* translators: 1: platform name, 2: example of a valid value. */
			return self::invalid( sprintf( __( '%1$s: that is not a valid ID. It looks like %2$s.', 'liteforge-site-tools' ), $tag['name'], $tag['example'] ) );
		}
		return $value;
	}

	/**
	 * Whether a stored identifier is valid. Checked again before use, because the database can be changed elsewhere.
	 *
	 * @param string $platform Tag identifier.
	 * @param mixed  $value    Stored value.
	 * @return bool
	 */
	public static function is_tag( string $platform, $value ): bool {
		return is_string( $value ) && (bool) preg_match( self::tags()[ $platform ]['pattern'], $value );
	}

	/**
	 * Whether a conversion target is valid for a platform.
	 *
	 * @param string $platform Tag identifier.
	 * @param mixed  $value    Stored value.
	 * @return bool
	 */
	public static function is_target( string $platform, $value ): bool {
		$target = self::tags()[ $platform ]['target'] ?? null;
		if ( ! $target || ! is_string( $value ) ) {
			return false;
		}
		return isset( $target['choices'] ) ? in_array( $value, $target['choices'], true ) : (bool) preg_match( $target['pattern'], $value );
	}

	/**
	 * Reads a verification token from a token or a whole meta tag.
	 *
	 * @param string $service Verification identifier.
	 * @param string $raw     What the owner pasted.
	 * @return string|\WP_Error Token, or an empty string for empty input.
	 */
	public static function clean_verification( string $service, string $raw ) {
		$all   = self::verifications();
		$value = trim( $raw );
		if ( str_contains( $value, '<' ) ) {
			$tag   = new \WP_HTML_Tag_Processor( $value );
			$names = array_column( $all, 'name', 'meta' );
			$value = null;
			while ( $tag->next_tag( 'META' ) ) {
				$name = strtolower( (string) $tag->get_attribute( 'name' ) );
				if ( $name === $all[ $service ]['meta'] ) {
					$value = trim( (string) $tag->get_attribute( 'content' ) );
					break;
				}
				if ( isset( $names[ $name ] ) ) {
					/* translators: 1: service the tag belongs to, 2: service it was entered for. */
					return self::invalid( sprintf( __( 'That tag is for %1$s, not for %2$s. Paste it in the other field.', 'liteforge-site-tools' ), $names[ $name ], $all[ $service ]['name'] ) );
				}
			}
			if ( null === $value ) {
				/* translators: 1: service name, 2: name of the meta tag. */
				return self::invalid( sprintf( __( '%1$s: paste a meta tag with the name %2$s, or only its content.', 'liteforge-site-tools' ), $all[ $service ]['name'], $all[ $service ]['meta'] ) );
			}
		}
		if ( '' !== $value && ! preg_match( $all[ $service ]['pattern'], $value ) ) {
			/* translators: 1: service name, 2: example of the meta tag. */
			return self::invalid( sprintf( __( '%1$s: that is not a valid verification code. Paste the whole tag, which looks like %2$s.', 'liteforge-site-tools' ), $all[ $service ]['name'], $all[ $service ]['example'] ) );
		}
		return $value;
	}

	/**
	 * Checks a key for one of the services here.
	 *
	 * @param string $service Service identifier.
	 * @param string $raw     What the owner pasted.
	 * @return array{value: string, note: string}|\WP_Error
	 */
	public static function clean_key( string $service, string $raw ) {
		$value = trim( $raw );
		$note  = '';
		switch ( $service ) {
			case 'hubspot':
				if ( ! preg_match( '/^pat-[a-z0-9]{2,8}-[A-Za-z0-9-]{20,100}$/D', $value ) ) {
					return self::invalid( __( 'That is not a HubSpot service key. It starts with pat-, for example pat-na1-.', 'liteforge-site-tools' ) );
				}
				break;
			case 'mailchimp':
				// The end of the key becomes part of the host name, so its form matters.
				if ( ! preg_match( '/^[A-Za-z0-9]{20,64}-[a-z]{2}\d{1,3}$/D', $value ) ) {
					return self::invalid( __( 'That is not a Mailchimp API key. It ends with a dash and a server name such as us6.', 'liteforge-site-tools' ) );
				}
				break;
			case 'brevo':
				if ( str_starts_with( $value, 'xsmtpsib-' ) ) {
					return self::invalid( __( 'That is an SMTP key. Create a key on the API keys tab in Brevo. It starts with xkeysib-.', 'liteforge-site-tools' ) );
				}
				if ( ! preg_match( '/^xkeysib-[A-Za-z0-9-]{20,200}$/D', $value ) ) {
					return self::invalid( __( 'That is not a Brevo API key. It starts with xkeysib-.', 'liteforge-site-tools' ) );
				}
				break;
			case 'webhook':
				if ( ! preg_match( '/^[\x21-\x7E]{24,200}$/D', $value ) ) {
					return self::invalid( __( 'The signing secret needs 24 to 200 characters without spaces.', 'liteforge-site-tools' ) );
				}
				break;
			case 'google':
				$key = Google::parse_key( $value );
				if ( is_wp_error( $key ) ) {
					return $key;
				}
				$value = (string) wp_json_encode( $key, JSON_UNESCAPED_SLASHES );
				$note  = $key['client_email'];
				break;
		}
		return compact( 'value', 'note' );
	}

	/**
	 * Error for a value the owner has to correct.
	 *
	 * @param string $message Explanation.
	 * @return \WP_Error
	 */
	public static function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'lfst_connections_invalid', $message, array( 'status' => 400 ) );
	}
}
