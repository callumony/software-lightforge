<?php
/**
 * Structured data rules: the single source for form fields, guidance and server-side validation.
 *
 * Checked: 2026-12-29.
 * Source: Google Search Central structured data documentation, https://developers.google.com/search/docs/appearance/structured-data/
 * (one page per type, linked in "docs"). Types without a Google feature follow the https://schema.org vocabulary.
 * Google stopped showing FAQ rich results on 2026-05-07 and removed that documentation page on 2026-06-15.
 *
 * Property keys: label, kind, level (required, recommended, optional), repeat, fields (for groups and entities), options
 * (for enum), help, advice (replaces the default "missing" message), bind_only, drop (omit the group while a required
 * value is missing), one_of (at least one must be present).
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Schema;

defined( 'ABSPATH' ) || exit;

$lfst_docs    = 'https://developers.google.com/search/docs/appearance/structured-data/';
$lfst_days    = array(
	'Monday'    => __( 'Monday', 'liteforge-site-tools' ),
	'Tuesday'   => __( 'Tuesday', 'liteforge-site-tools' ),
	'Wednesday' => __( 'Wednesday', 'liteforge-site-tools' ),
	'Thursday'  => __( 'Thursday', 'liteforge-site-tools' ),
	'Friday'    => __( 'Friday', 'liteforge-site-tools' ),
	'Saturday'  => __( 'Saturday', 'liteforge-site-tools' ),
	'Sunday'    => __( 'Sunday', 'liteforge-site-tools' ),
);
$lfst_address = array(
	'label'  => __( 'Address', 'liteforge-site-tools' ),
	'kind'   => 'group',
	'type'   => 'PostalAddress',
	'level'  => 'recommended',
	'fields' => array(
		'streetAddress'   => array(
			'label' => __( 'Street address', 'liteforge-site-tools' ),
			'kind'  => 'text',
			'level' => 'recommended',
		),
		'addressLocality' => array(
			'label' => __( 'Town or city', 'liteforge-site-tools' ),
			'kind'  => 'text',
			'level' => 'recommended',
		),
		'addressRegion'   => array(
			'label' => __( 'State, province or region', 'liteforge-site-tools' ),
			'kind'  => 'text',
			'level' => 'optional',
		),
		'postalCode'      => array(
			'label' => __( 'Postal code', 'liteforge-site-tools' ),
			'kind'  => 'text',
			'level' => 'recommended',
		),
		'addressCountry'  => array(
			'label' => __( 'Country code', 'liteforge-site-tools' ),
			'kind'  => 'country',
			'level' => 'recommended',
			'help'  => __( 'Two letters, such as US, CA or GB.', 'liteforge-site-tools' ),
		),
	),
);
$lfst_phone   = array(
	'label' => __( 'Phone', 'liteforge-site-tools' ),
	'kind'  => 'phone',
	'level' => 'recommended',
	'help'  => __( 'Include the country and area code, such as +1 604 555 0100.', 'liteforge-site-tools' ),
);
$lfst_same_as = array(
	'label'  => __( 'Profile links', 'liteforge-site-tools' ),
	'kind'   => 'url',
	'level'  => 'recommended',
	'repeat' => true,
	'help'   => __( 'Pages elsewhere that identify the same organization or person, such as social profiles.', 'liteforge-site-tools' ),
);
$lfst_name    = array(
	'label' => __( 'Name', 'liteforge-site-tools' ),
	'kind'  => 'text',
	'level' => 'required',
);
$lfst_url     = array(
	'label' => __( 'URL', 'liteforge-site-tools' ),
	'kind'  => 'url',
	'level' => 'recommended',
);
$lfst_text    = array(
	'label' => __( 'Description', 'liteforge-site-tools' ),
	'kind'  => 'longtext',
	'level' => 'recommended',
);
$lfst_image   = array(
	'label' => __( 'Image', 'liteforge-site-tools' ),
	'kind'  => 'image',
	'level' => 'recommended',
);
$lfst_dates   = array(
	'datePublished' => array(
		'label' => __( 'Date published', 'liteforge-site-tools' ),
		'kind'  => 'date',
		'level' => 'recommended',
	),
	'dateModified'  => array(
		'label' => __( 'Date modified', 'liteforge-site-tools' ),
		'kind'  => 'date',
		'level' => 'recommended',
	),
);
$lfst_author  = array(
	'label'  => __( 'Author', 'liteforge-site-tools' ),
	'kind'   => 'entity',
	'type'   => 'Person',
	'level'  => 'recommended',
	'repeat' => true,
	'help'   => __( 'Add each author separately. Enter only the name, without a job title or company.', 'liteforge-site-tools' ),
	'fields' => array(
		'name'   => $lfst_name,
		'url'    => array( 'help' => __( 'A page that identifies the author.', 'liteforge-site-tools' ) ) + $lfst_url,
		'sameAs' => array( 'level' => 'optional' ) + $lfst_same_as,
	),
);
$lfst_org_ref = array(
	'label'  => __( 'Publisher', 'liteforge-site-tools' ),
	'kind'   => 'entity',
	'type'   => 'Organization',
	'level'  => 'optional',
	'fields' => array(
		'name' => $lfst_name,
		'url'  => $lfst_url,
		'logo' => array( 'label' => __( 'Logo', 'liteforge-site-tools' ) ) + $lfst_image,
	),
);
$lfst_org     = array(
	'name'          => $lfst_name,
	'url'           => $lfst_url,
	'logo'          => array(
		'label' => __( 'Logo', 'liteforge-site-tools' ),
		'kind'  => 'image',
		'level' => 'recommended',
		'help'  => __( 'At least 112 by 112 pixels.', 'liteforge-site-tools' ),
	),
	'description'   => $lfst_text,
	'telephone'     => $lfst_phone,
	'email'         => array(
		'label' => __( 'Email', 'liteforge-site-tools' ),
		'kind'  => 'email',
		'level' => 'recommended',
	),
	'address'       => $lfst_address,
	'sameAs'        => $lfst_same_as,
	'alternateName' => array(
		'label' => __( 'Other name', 'liteforge-site-tools' ),
		'kind'  => 'text',
		'level' => 'optional',
	),
	'legalName'     => array(
		'label' => __( 'Registered legal name', 'liteforge-site-tools' ),
		'kind'  => 'text',
		'level' => 'optional',
	),
	'foundingDate'  => array(
		'label' => __( 'Founding date', 'liteforge-site-tools' ),
		'kind'  => 'date',
		'level' => 'optional',
	),
	'vatID'         => array(
		'label' => __( 'VAT number', 'liteforge-site-tools' ),
		'kind'  => 'text',
		'level' => 'optional',
	),
	'taxID'         => array(
		'label' => __( 'Tax number', 'liteforge-site-tools' ),
		'kind'  => 'text',
		'level' => 'optional',
	),
	'contactPoint'  => array(
		'label'  => __( 'Contact points', 'liteforge-site-tools' ),
		'kind'   => 'group',
		'type'   => 'ContactPoint',
		'level'  => 'optional',
		'repeat' => true,
		'fields' => array(
			'contactType' => array(
				'label' => __( 'Purpose, such as customer service', 'liteforge-site-tools' ),
				'kind'  => 'text',
				'level' => 'optional',
			),
			'telephone'   => $lfst_phone,
			'email'       => array(
				'label' => __( 'Email', 'liteforge-site-tools' ),
				'kind'  => 'email',
				'level' => 'recommended',
			),
		),
	),
);

return array(
	'checked' => '2026-12-29',
	'source'  => 'https://developers.google.com/search/docs/appearance/structured-data/',
	'types'   => array(
		'Organization'   => array(
			'label'    => __( 'Organization', 'liteforge-site-tools' ),
			'docs'     => $lfst_docs . 'organization',
			'use'      => array( 'entity', 'page' ),
			'note'     => __( 'Google requires no fields for organizations and recommends the ones that apply to you.', 'liteforge-site-tools' ),
			'subtypes' => array( 'Organization', 'Corporation', 'EducationalOrganization', 'GovernmentOrganization', 'NGO', 'OnlineStore', 'SportsOrganization' ),
			'fields'   => $lfst_org,
			'defaults' => array(
				'name' => array( 'bind' => 'site_name' ),
				'url'  => array( 'bind' => 'site_url' ),
				'logo' => array( 'bind' => 'site_logo' ),
			),
		),
		'LocalBusiness'  => array(
			'label'    => __( 'Local business', 'liteforge-site-tools' ),
			'docs'     => $lfst_docs . 'local-business',
			'use'      => array( 'entity', 'rule', 'page' ),
			'note'     => __( 'Choose the most specific type. There is no rating field: Google does not show stars for reviews that a business publishes about itself.', 'liteforge-site-tools' ),
			'subtypes' => array( 'LocalBusiness', 'AccountingService', 'AutoRepair', 'Bakery', 'BarOrPub', 'BeautySalon', 'CafeOrCoffeeShop', 'ChildCare', 'Dentist', 'Electrician', 'ExerciseGym', 'Florist', 'GeneralContractor', 'GroceryStore', 'HairSalon', 'Hotel', 'HousePainter', 'LegalService', 'Locksmith', 'MedicalClinic', 'MovingCompany', 'Plumber', 'ProfessionalService', 'RealEstateAgent', 'Restaurant', 'RoofingContractor', 'Store', 'VeterinaryCare' ),
			'fields'   => array(
				'name'                      => $lfst_name,
				'address'                   => array( 'level' => 'required' ) + $lfst_address,
				'telephone'                 => $lfst_phone,
				'url'                       => $lfst_url,
				'geo'                       => array(
					'label'  => __( 'Map position', 'liteforge-site-tools' ),
					'kind'   => 'group',
					'type'   => 'GeoCoordinates',
					'level'  => 'recommended',
					'drop'   => true,
					'fields' => array(
						'latitude'  => array(
							'label' => __( 'Latitude', 'liteforge-site-tools' ),
							'kind'  => 'coordinate',
							'max'   => 90,
							'level' => 'required',
							'help'  => __( 'Use at least 5 decimal places.', 'liteforge-site-tools' ),
						),
						'longitude' => array(
							'label' => __( 'Longitude', 'liteforge-site-tools' ),
							'kind'  => 'coordinate',
							'max'   => 180,
							'level' => 'required',
							'help'  => __( 'Use at least 5 decimal places.', 'liteforge-site-tools' ),
						),
					),
				),
				'openingHoursSpecification' => array(
					'label'  => __( 'Opening hours', 'liteforge-site-tools' ),
					'kind'   => 'group',
					'type'   => 'OpeningHoursSpecification',
					'level'  => 'recommended',
					'repeat' => true,
					'drop'   => true,
					'help'   => __( 'Open 24 hours: 00:00 to 23:59. Closed all day: 00:00 to 00:00.', 'liteforge-site-tools' ),
					'fields' => array(
						'dayOfWeek'    => array(
							'label'   => __( 'Days', 'liteforge-site-tools' ),
							'kind'    => 'enum',
							'options' => $lfst_days,
							'repeat'  => true,
							'level'   => 'recommended',
						),
						'opens'        => array(
							'label' => __( 'Opens', 'liteforge-site-tools' ),
							'kind'  => 'time',
							'level' => 'required',
						),
						'closes'       => array(
							'label' => __( 'Closes', 'liteforge-site-tools' ),
							'kind'  => 'time',
							'level' => 'required',
						),
						'validFrom'    => array(
							'label' => __( 'Seasonal hours start', 'liteforge-site-tools' ),
							'kind'  => 'date',
							'level' => 'optional',
						),
						'validThrough' => array(
							'label' => __( 'Seasonal hours end', 'liteforge-site-tools' ),
							'kind'  => 'date',
							'level' => 'optional',
						),
					),
				),
				'priceRange'                => array(
					'label' => __( 'Price range', 'liteforge-site-tools' ),
					'kind'  => 'text',
					'max'   => 99,
					'level' => 'recommended',
					'help'  => __( 'Shorter than 100 characters, such as $10 to $25.', 'liteforge-site-tools' ),
				),
				'image'                     => array( 'level' => 'optional' ) + $lfst_image,
				'logo'                      => array( 'level' => 'optional' ) + $lfst_org['logo'],
				'description'               => array( 'level' => 'optional' ) + $lfst_text,
				'email'                     => array( 'level' => 'optional' ) + $lfst_org['email'],
				'sameAs'                    => array( 'level' => 'optional' ) + $lfst_same_as,
				'legalName'                 => $lfst_org['legalName'],
				'vatID'                     => $lfst_org['vatID'],
				'servesCuisine'             => array(
					'label' => __( 'Cuisine (restaurants)', 'liteforge-site-tools' ),
					'kind'  => 'text',
					'level' => 'optional',
				),
				'menu'                      => array(
					'label' => __( 'Menu URL (food businesses)', 'liteforge-site-tools' ),
					'kind'  => 'url',
					'level' => 'optional',
				),
			),
			'defaults' => array(
				'name' => array( 'bind' => 'site_name' ),
				'url'  => array( 'bind' => 'site_url' ),
				'logo' => array( 'bind' => 'site_logo' ),
			),
			'page'     => array(
				'name' => array( 'bind' => 'post_title' ),
				'url'  => array( 'bind' => 'permalink' ),
			),
		),
		'Person'         => array(
			'label'    => __( 'Person', 'liteforge-site-tools' ),
			'docs'     => $lfst_docs . 'profile-page',
			'use'      => array( 'entity', 'rule', 'page' ),
			'fields'   => array(
				'name'          => $lfst_name,
				'url'           => array( 'level' => 'optional' ) + $lfst_url,
				'image'         => $lfst_image,
				'description'   => $lfst_text,
				'sameAs'        => $lfst_same_as,
				'jobTitle'      => array(
					'label' => __( 'Job title', 'liteforge-site-tools' ),
					'kind'  => 'text',
					'level' => 'optional',
				),
				'alternateName' => array(
					'label' => __( 'Other name or handle', 'liteforge-site-tools' ),
					'kind'  => 'text',
					'level' => 'optional',
				),
				'worksFor'      => array( 'label' => __( 'Works for', 'liteforge-site-tools' ) ) + $lfst_org_ref,
			),
			'defaults' => array( 'url' => array( 'bind' => 'site_url' ) ),
			'page'     => array(
				'name'  => array( 'bind' => 'post_title' ),
				'url'   => array( 'bind' => 'permalink' ),
				'image' => array( 'bind' => 'featured_image' ),
			),
		),
		'WebSite'        => array(
			'label'    => __( 'Website', 'liteforge-site-tools' ),
			'docs'     => 'https://developers.google.com/search/docs/appearance/site-names',
			'use'      => array( 'site' ),
			'fields'   => array(
				'name'          => $lfst_name,
				'url'           => array( 'level' => 'required' ) + $lfst_url,
				'alternateName' => array(
					'label'  => __( 'Other names', 'liteforge-site-tools' ),
					'kind'   => 'text',
					'level'  => 'recommended',
					'repeat' => true,
					'help'   => __( 'A shorter name or acronym that people know the site by, in order of preference.', 'liteforge-site-tools' ),
				),
				'description'   => array( 'level' => 'optional' ) + $lfst_text,
				'inLanguage'    => array(
					'label' => __( 'Language code', 'liteforge-site-tools' ),
					'kind'  => 'text',
					'level' => 'optional',
				),
				'publisher'     => $lfst_org_ref,
			),
			'defaults' => array(
				'name'        => array( 'bind' => 'site_name' ),
				'url'         => array( 'bind' => 'site_url' ),
				'description' => array( 'bind' => 'site_description' ),
				'inLanguage'  => array( 'bind' => 'site_language' ),
				'publisher'   => array( 'ref' => 'identity' ),
			),
		),
		'WebPage'        => array(
			'label'    => __( 'Web page', 'liteforge-site-tools' ),
			'docs'     => 'https://schema.org/WebPage',
			'use'      => array( 'rule', 'page' ),
			'note'     => __( 'Describes the page and connects the other items. Google has no search feature for it.', 'liteforge-site-tools' ),
			'subtypes' => array( 'WebPage', 'AboutPage', 'CheckoutPage', 'CollectionPage', 'ContactPage', 'ItemPage', 'ProfilePage' ),
			'fields'   => array(
				'name'               => $lfst_name,
				'url'                => array( 'level' => 'required' ) + $lfst_url,
				'description'        => array( 'level' => 'optional' ) + $lfst_text,
				'primaryImageOfPage' => array(
					'label' => __( 'Main image', 'liteforge-site-tools' ),
					'kind'  => 'image',
					'level' => 'optional',
				),
				'datePublished'      => array( 'level' => 'optional' ) + $lfst_dates['datePublished'],
				'dateModified'       => array( 'level' => 'optional' ) + $lfst_dates['dateModified'],
				'inLanguage'         => array(
					'label' => __( 'Language code', 'liteforge-site-tools' ),
					'kind'  => 'text',
					'level' => 'optional',
				),
				'mainEntity'         => array(
					'label'  => __( 'Main subject', 'liteforge-site-tools' ),
					'kind'   => 'entity',
					'type'   => 'Thing',
					'level'  => 'optional',
					'fields' => array(
						'name' => $lfst_name,
						'url'  => $lfst_url,
					),
				),
			),
			'defaults' => array(
				'name'               => array( 'bind' => 'post_title' ),
				'url'                => array( 'bind' => 'permalink' ),
				'description'        => array( 'bind' => 'post_excerpt' ),
				'primaryImageOfPage' => array( 'bind' => 'featured_image' ),
				'datePublished'      => array( 'bind' => 'date_published' ),
				'dateModified'       => array( 'bind' => 'date_modified' ),
				'inLanguage'         => array( 'bind' => 'site_language' ),
			),
		),
		'Article'        => array(
			'label'    => __( 'Article', 'liteforge-site-tools' ),
			'docs'     => $lfst_docs . 'article',
			'use'      => array( 'rule', 'page' ),
			'note'     => __( 'Google requires no fields for articles. The headline is required here because an article without one is not useful.', 'liteforge-site-tools' ),
			'subtypes' => array( 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle' ),
			'fields'   => array(
				'headline'      => array(
					'label' => __( 'Headline', 'liteforge-site-tools' ),
					'kind'  => 'text',
					'level' => 'required',
				),
				'image'         => array(
					'repeat' => true,
					'help'   => __( 'Use large images that represent the article, ideally in 16:9, 4:3 and 1:1 shapes.', 'liteforge-site-tools' ),
				) + $lfst_image,
				'datePublished' => $lfst_dates['datePublished'],
				'dateModified'  => $lfst_dates['dateModified'],
				'author'        => $lfst_author,
				'description'   => array( 'level' => 'optional' ) + $lfst_text,
				'publisher'     => $lfst_org_ref,
			),
			'defaults' => array(
				'headline'      => array( 'bind' => 'post_title' ),
				'image'         => array( 'bind' => 'featured_image' ),
				'datePublished' => array( 'bind' => 'date_published' ),
				'dateModified'  => array( 'bind' => 'date_modified' ),
				'description'   => array( 'bind' => 'post_excerpt' ),
				'publisher'     => array( 'ref' => 'identity' ),
				'author'        => array(
					'props' => array(
						'name' => array( 'bind' => 'author_name' ),
						'url'  => array( 'bind' => 'author_url' ),
					),
				),
			),
		),
		'BreadcrumbList' => array(
			'label'  => __( 'Breadcrumbs', 'liteforge-site-tools' ),
			'docs'   => $lfst_docs . 'breadcrumb',
			'use'    => array( 'page' ),
			'note'   => __( 'Built from the page hierarchy. Add items only to replace the automatic trail; at least two are needed.', 'liteforge-site-tools' ),
			'fields' => array(
				'itemListElement' => array(
					'label'  => __( 'Items, starting from the home page', 'liteforge-site-tools' ),
					'kind'   => 'group',
					'type'   => 'ListItem',
					'level'  => 'optional',
					'repeat' => true,
					'drop'   => true,
					'fields' => array(
						'name' => $lfst_name,
						'item' => array( 'level' => 'required' ) + $lfst_url,
					),
				),
			),
		),
		'Product'        => array(
			'label'    => __( 'Product', 'liteforge-site-tools' ),
			'docs'     => $lfst_docs . 'product-snippet',
			'use'      => array( 'rule', 'page' ),
			'note'     => __( 'Use only on a page about one product. An offer is printed only when it has a price, and a rating only when it comes from stored data.', 'liteforge-site-tools' ),
			'one_of'   => array( 'offers', 'aggregateRating' ),
			'fields'   => array(
				'name'            => $lfst_name,
				'offers'          => array(
					'label'  => __( 'Offer', 'liteforge-site-tools' ),
					'kind'   => 'group',
					'type'   => 'Offer',
					'level'  => 'recommended',
					'drop'   => true,
					'fields' => array(
						'price'           => array(
							'label' => __( 'Price', 'liteforge-site-tools' ),
							'kind'  => 'price',
							'level' => 'required',
							'help'  => __( 'Digits with a dot for decimals, such as 1299.00. It must match the price shown on the page.', 'liteforge-site-tools' ),
						),
						'priceCurrency'   => array(
							'label' => __( 'Currency code', 'liteforge-site-tools' ),
							'kind'  => 'currency',
							'level' => 'recommended',
							'help'  => __( 'Three letters, such as USD, CAD or EUR.', 'liteforge-site-tools' ),
						),
						'availability'    => array(
							'label'   => __( 'Availability', 'liteforge-site-tools' ),
							'kind'    => 'enum',
							'prefix'  => 'https://schema.org/',
							'level'   => 'recommended',
							'options' => array(
								'InStock'             => __( 'In stock', 'liteforge-site-tools' ),
								'OutOfStock'          => __( 'Out of stock', 'liteforge-site-tools' ),
								'PreOrder'            => __( 'Pre-order', 'liteforge-site-tools' ),
								'BackOrder'           => __( 'Back order', 'liteforge-site-tools' ),
								'LimitedAvailability' => __( 'Limited availability', 'liteforge-site-tools' ),
								'InStoreOnly'         => __( 'In store only', 'liteforge-site-tools' ),
								'OnlineOnly'          => __( 'Online only', 'liteforge-site-tools' ),
								'SoldOut'             => __( 'Sold out', 'liteforge-site-tools' ),
								'Discontinued'        => __( 'Discontinued', 'liteforge-site-tools' ),
							),
						),
						'priceValidUntil' => array(
							'label'  => __( 'Price valid until', 'liteforge-site-tools' ),
							'kind'   => 'date',
							'level'  => 'recommended',
							'advice' => __( 'Add an end date for the price if it has one.', 'liteforge-site-tools' ),
						),
						'url'             => array( 'level' => 'optional' ) + $lfst_url,
					),
				),
				'aggregateRating' => array(
					'label'  => __( 'Average rating', 'liteforge-site-tools' ),
					'kind'   => 'group',
					'type'   => 'AggregateRating',
					'level'  => 'recommended',
					'drop'   => true,
					'one_of' => array( 'reviewCount', 'ratingCount' ),
					'help'   => __( 'Ratings can only be read from stored data, never typed in. They are left out when the source is empty.', 'liteforge-site-tools' ),
					'advice' => __( 'If this page shows real customer ratings, connect them. Otherwise leave the rating out.', 'liteforge-site-tools' ),
					'fields' => array(
						'ratingValue' => array(
							'label'     => __( 'Average rating value', 'liteforge-site-tools' ),
							'kind'      => 'count',
							'level'     => 'required',
							'bind_only' => true,
						),
						'reviewCount' => array(
							'label'     => __( 'Number of reviews', 'liteforge-site-tools' ),
							'kind'      => 'count',
							'level'     => 'optional',
							'whole'     => true,
							'bind_only' => true,
						),
						'ratingCount' => array(
							'label'     => __( 'Number of ratings', 'liteforge-site-tools' ),
							'kind'      => 'count',
							'level'     => 'optional',
							'whole'     => true,
							'bind_only' => true,
						),
						'bestRating'  => array(
							'label'     => __( 'Highest possible rating', 'liteforge-site-tools' ),
							'kind'      => 'count',
							'level'     => 'optional',
							'bind_only' => true,
							'help'      => __( 'Needed only if the scale does not end at 5.', 'liteforge-site-tools' ),
						),
					),
				),
				'image'           => array( 'repeat' => true ) + $lfst_image,
				'description'     => $lfst_text,
				'brand'           => array(
					'label'  => __( 'Brand', 'liteforge-site-tools' ),
					'kind'   => 'group',
					'type'   => 'Brand',
					'level'  => 'optional',
					'fields' => array( 'name' => $lfst_name ),
				),
				'sku'             => array(
					'label' => __( 'SKU', 'liteforge-site-tools' ),
					'kind'  => 'text',
					'level' => 'optional',
				),
				'gtin'            => array(
					'label' => __( 'GTIN (barcode number)', 'liteforge-site-tools' ),
					'kind'  => 'text',
					'level' => 'optional',
				),
				'mpn'             => array(
					'label' => __( 'Manufacturer part number', 'liteforge-site-tools' ),
					'kind'  => 'text',
					'level' => 'optional',
				),
				'url'             => array( 'level' => 'optional' ) + $lfst_url,
			),
			'defaults' => array(
				'name'        => array( 'bind' => 'post_title' ),
				'description' => array( 'bind' => 'post_excerpt' ),
				'image'       => array( 'bind' => 'featured_image' ),
				'url'         => array( 'bind' => 'permalink' ),
			),
		),
		'FAQPage'        => array(
			'label'  => __( 'FAQ page', 'liteforge-site-tools' ),
			'docs'   => 'https://schema.org/FAQPage',
			'use'    => array( 'rule', 'page' ),
			'note'   => __( 'Google stopped showing FAQ rich results in May 2026. The type is still valid, and other search engines and tools may read it.', 'liteforge-site-tools' ),
			'fields' => array(
				'mainEntity' => array(
					'label'  => __( 'Questions to add to those found in the page', 'liteforge-site-tools' ),
					'kind'   => 'group',
					'type'   => 'Question',
					'level'  => 'optional',
					'repeat' => true,
					'drop'   => true,
					'help'   => __( 'Questions and answers must also be visible on the page.', 'liteforge-site-tools' ),
					'fields' => array(
						'name'   => array( 'label' => __( 'Question', 'liteforge-site-tools' ) ) + $lfst_name,
						'answer' => array(
							'label' => __( 'Answer', 'liteforge-site-tools' ),
							'kind'  => 'html',
							'level' => 'required',
						),
					),
				),
			),
		),
	),
);
