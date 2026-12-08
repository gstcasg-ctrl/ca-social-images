<?php
/**
 * Plugin Name:       CASG Article Sync
 * Plugin URI:        https://casagargoyal.in/
 * Description:       Publishes verified blog articles for casagargoyal.in from the gstcasg-ctrl/ca-social-images repository, adds FAQ and author schema for search and AI answer engines, and keeps llms.txt current.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            CA Sagar Goyal
 * License:           GPL-2.0-or-later
 * Text Domain:       casg-article-sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only remote host this plugin ever reads from. Hardcoded on purpose:
 * the manifest can name which articles to publish, never where to fetch them.
 */
define( 'CASG_RAW_BASE', 'https://raw.githubusercontent.com/gstcasg-ctrl/ca-social-images/main/' );
define( 'CASG_MANIFEST_PATH', 'site-content/manifest.json' );
define( 'CASG_CRON_HOOK', 'casg_article_sync_run' );
define( 'CASG_LOG_OPTION', 'casg_sync_log' );
define( 'CASG_AUTHOR_OPTION', 'casg_sync_author_id' );
define( 'CASG_MAX_BYTES', 2097152 );

/* -------------------------------------------------------------------------
 * The practice's own details. Used for the author/publisher schema and
 * llms.txt. Change here if the office or number ever changes.
 * ---------------------------------------------------------------------- */
function casg_profile() {
	return array(
		'name'      => 'CA Sagar Goyal',
		'job_title' => 'Chartered Accountant',
		'street'    => '91 Rajendra Park, Nangloi',
		'city'      => 'Delhi',
		'region'    => 'Delhi',
		'postcode'  => '110041',
		'country'   => 'IN',
		'phone'     => '+91 98114 01041',
		'email'     => 'mail.casagar@gmail.com',
		'hours'     => 'Mo-Sa 11:00-18:00',
		'blurb'     => 'Chartered Accountant in Nangloi, Delhi. Verified, practical guidance on Indian GST, income tax, TDS and ROC compliance for small businesses and traders.',
	);
}

/* =========================================================================
 * Activation / deactivation
 * ====================================================================== */

register_activation_hook( __FILE__, 'casg_activate' );
function casg_activate() {
	if ( ! wp_next_scheduled( CASG_CRON_HOOK ) ) {
		wp_schedule_event( time() + 300, 'hourly', CASG_CRON_HOOK );
	}
	if ( false === get_option( CASG_AUTHOR_OPTION, false ) ) {
		update_option( CASG_AUTHOR_OPTION, 1 );
	}
}

register_deactivation_hook( __FILE__, 'casg_deactivate' );
function casg_deactivate() {
	$ts = wp_next_scheduled( CASG_CRON_HOOK );
	if ( $ts ) {
		wp_unschedule_event( $ts, CASG_CRON_HOOK );
	}
}

add_action( CASG_CRON_HOOK, 'casg_sync_run' );

/* =========================================================================
 * Fetching
 * ====================================================================== */

/**
 * Read one file from the pinned repository.
 *
 * @param string $path Repo-relative path.
 * @return string|WP_Error
 */
function casg_fetch( $path ) {
	$url = CASG_RAW_BASE . ltrim( $path, '/' );

	$res = wp_remote_get(
		$url,
		array(
			'timeout'     => 20,
			'redirection' => 3,
			'headers'     => array( 'Accept' => '*/*' ),
		)
	);

	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'casg_http', $path . ': ' . $res->get_error_message() );
	}

	$code = (int) wp_remote_retrieve_response_code( $res );
	if ( 200 !== $code ) {
		return new WP_Error( 'casg_http', $path . ': HTTP ' . $code );
	}

	$body = wp_remote_retrieve_body( $res );
	if ( '' === $body ) {
		return new WP_Error( 'casg_empty', $path . ': empty file' );
	}
	if ( strlen( $body ) > CASG_MAX_BYTES ) {
		return new WP_Error( 'casg_big', $path . ': larger than 2 MB, refused' );
	}

	return $body;
}

/* =========================================================================
 * The sync itself
 * ====================================================================== */

function casg_sync_run() {
	$log      = array();
	$created  = 0;
	$log[]    = 'Run started ' . current_time( 'Y-m-d H:i' ) . ' IST';

	$raw = casg_fetch( CASG_MANIFEST_PATH );
	if ( is_wp_error( $raw ) ) {
		$log[] = 'FAILED reading manifest — ' . $raw->get_error_message();
		casg_log_write( $log );
		return;
	}

	$manifest = json_decode( $raw, true );
	if ( ! is_array( $manifest ) || empty( $manifest['articles'] ) || ! is_array( $manifest['articles'] ) ) {
		$log[] = 'FAILED — manifest.json has no usable "articles" list';
		casg_log_write( $log );
		return;
	}

	foreach ( $manifest['articles'] as $dir ) {
		// Folder names only. Blocks path traversal and absolute URLs outright.
		if ( ! is_string( $dir ) || ! preg_match( '#^[A-Za-z0-9._-]{1,120}$#', $dir ) ) {
			$log[] = 'skipped — unsafe folder name in manifest';
			continue;
		}

		$result = casg_publish_article( $dir );

		if ( is_wp_error( $result ) ) {
			$log[] = 'ERROR ' . $dir . ' — ' . $result->get_error_message();
		} elseif ( 'exists' === $result ) {
			// Already on the site. Silent: this is the normal case every hour.
			continue;
		} else {
			$log[] = 'published ' . $dir . ' → post ' . $result;
			++$created;
		}
	}

	$log[] = $created ? ( $created . ' new article(s) published' ) : 'nothing new to publish';

	$llms = casg_write_llms_txt();
	$log[] = is_wp_error( $llms ) ? ( 'llms.txt not written — ' . $llms->get_error_message() ) : 'llms.txt refreshed';

	casg_log_write( $log );
}

/**
 * Publish one article folder.
 *
 * @param string $dir Folder name under site-content/articles/.
 * @return int|string|WP_Error Post ID, the string "exists", or WP_Error.
 */
function casg_publish_article( $dir ) {
	$meta_raw = casg_fetch( 'site-content/articles/' . $dir . '/meta.json' );
	if ( is_wp_error( $meta_raw ) ) {
		return $meta_raw;
	}

	$meta = json_decode( $meta_raw, true );
	if ( ! is_array( $meta ) || empty( $meta['title'] ) || empty( $meta['slug'] ) ) {
		return new WP_Error( 'casg_meta', 'meta.json needs at least a title and a slug' );
	}

	$slug = sanitize_title( $meta['slug'] );
	if ( '' === $slug ) {
		return new WP_Error( 'casg_meta', 'slug is empty after sanitising' );
	}

	/*
	 * Never publish the same slug twice, whatever the manifest says. If the post
	 * is already there but was put up by hand, adopt it: fill in the Rank Math
	 * description and the FAQ data so it gets the same schema as the rest.
	 * Title, content and date are left exactly as they are.
	 */
	$already = get_page_by_path( $slug, OBJECT, 'post' );
	if ( $already ) {
		casg_backfill_meta( $already->ID, $meta, $dir );
		return 'exists';
	}

	$content = casg_fetch( 'site-content/articles/' . $dir . '/content.html' );
	if ( is_wp_error( $content ) ) {
		return $content;
	}

	/*
	 * publish_date in meta.json is a plain site-local date, anchored at 09:00.
	 *
	 * Today's article must go live on this run, whatever the hour: the daily task
	 * runs at about 06:52 IST, and a post left in 'future' would sit there
	 * waiting for cron to fire again — which on a quiet site may be hours, long
	 * after the 09:30 Google Business post has linked to it. So a 09:00 anchor
	 * that is still ahead of us *on the same day* is clamped to now and
	 * published. Only a genuinely later date becomes a scheduled post.
	 */
	$status        = 'publish';
	$post_date     = current_time( 'mysql' );
	$post_date_gmt = get_gmt_from_date( $post_date );

	if ( ! empty( $meta['publish_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $meta['publish_date'] ) ) {
		$target  = $meta['publish_date'] . ' 09:00:00';
		$is_past = strtotime( get_gmt_from_date( $target ) . ' +0000' ) <= time();

		if ( $is_past ) {
			$post_date = $target;
		} elseif ( $meta['publish_date'] === current_time( 'Y-m-d' ) ) {
			$post_date = current_time( 'mysql' ); // Today, but before 09:00 — publish now.
		} else {
			$post_date = $target;
			$status    = 'future';
		}

		$post_date_gmt = get_gmt_from_date( $post_date );
	}

	$postarr = array(
		'post_title'   => wp_strip_all_tags( $meta['title'] ),
		'post_name'    => $slug,
		'post_content' => $content,
		'post_status'  => $status,
		'post_type'    => 'post',
		'post_author'  => (int) get_option( CASG_AUTHOR_OPTION, 1 ),
		'post_date'     => $post_date,
		'post_date_gmt' => $post_date_gmt,
		'post_excerpt' => isset( $meta['meta_description'] ) ? wp_strip_all_tags( $meta['meta_description'] ) : '',
	);

	if ( ! empty( $meta['category'] ) && is_string( $meta['category'] ) ) {
		$term = term_exists( $meta['category'], 'category' );
		if ( ! $term ) {
			$term = wp_insert_term( $meta['category'], 'category' );
		}
		if ( ! is_wp_error( $term ) && isset( $term['term_id'] ) ) {
			$postarr['post_category'] = array( (int) $term['term_id'] );
		}
	}

	/*
	 * The articles carry real <table> markup and inline <svg>. kses strips both,
	 * and during cron there is no logged-in user to be trusted with raw HTML,
	 * so the filters are lifted for this one insert and put straight back.
	 */
	$kses_was_on = has_filter( 'content_save_pre', 'wp_filter_post_kses' );
	if ( $kses_was_on ) {
		kses_remove_filters();
	}

	$post_id = wp_insert_post( $postarr, true );

	if ( $kses_was_on ) {
		kses_init_filters();
	}

	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}

	if ( ! empty( $meta['tags'] ) && is_array( $meta['tags'] ) ) {
		wp_set_post_terms( $post_id, array_map( 'sanitize_text_field', $meta['tags'] ), 'post_tag', false );
	}

	// Rank Math reads these, so each post gets a written meta description
	// instead of an auto-trimmed first paragraph.
	if ( ! empty( $meta['meta_description'] ) ) {
		update_post_meta( $post_id, 'rank_math_description', wp_strip_all_tags( $meta['meta_description'] ) );
	}
	if ( ! empty( $meta['focus_keyword'] ) ) {
		update_post_meta( $post_id, 'rank_math_focus_keyword', sanitize_text_field( $meta['focus_keyword'] ) );
	}

	// Kept for the FAQPage schema emitted on the front end.
	if ( ! empty( $meta['faq'] ) && is_array( $meta['faq'] ) ) {
		update_post_meta( $post_id, '_casg_faq', wp_json_encode( $meta['faq'] ) );
	}
	update_post_meta( $post_id, '_casg_source_dir', $dir );

	return $post_id;
}

/**
 * Give an already-published post the SEO meta it is missing, without
 * touching anything a human wrote.
 *
 * @param int    $post_id Post to top up.
 * @param array  $meta    Decoded meta.json.
 * @param string $dir     Source folder.
 */
function casg_backfill_meta( $post_id, $meta, $dir ) {
	if ( get_post_meta( $post_id, '_casg_source_dir', true ) ) {
		return; // Already adopted; nothing to do.
	}

	if ( ! empty( $meta['meta_description'] ) && ! get_post_meta( $post_id, 'rank_math_description', true ) ) {
		update_post_meta( $post_id, 'rank_math_description', wp_strip_all_tags( $meta['meta_description'] ) );
	}
	if ( ! empty( $meta['focus_keyword'] ) && ! get_post_meta( $post_id, 'rank_math_focus_keyword', true ) ) {
		update_post_meta( $post_id, 'rank_math_focus_keyword', sanitize_text_field( $meta['focus_keyword'] ) );
	}
	if ( ! empty( $meta['faq'] ) && is_array( $meta['faq'] ) ) {
		update_post_meta( $post_id, '_casg_faq', wp_json_encode( $meta['faq'] ) );
	}
	update_post_meta( $post_id, '_casg_source_dir', $dir );
}

/* =========================================================================
 * Schema for search engines and AI answer engines
 * ====================================================================== */

add_action( 'wp_head', 'casg_output_schema', 20 );
function casg_output_schema() {
	$want_business = (bool) get_option( 'casg_schema_business', 1 );
	$want_faq      = (bool) get_option( 'casg_schema_faq', 1 );

	if ( ! $want_business && ! $want_faq ) {
		return;
	}

	$p = casg_profile();

	$person = array(
		'@type'      => 'Person',
		'@id'        => home_url( '/#sagar-goyal' ),
		'name'       => $p['name'],
		'jobTitle'   => $p['job_title'],
		'telephone'  => $p['phone'],
		'email'      => $p['email'],
		'url'        => home_url( '/' ),
		'address'    => array(
			'@type'           => 'PostalAddress',
			'streetAddress'   => $p['street'],
			'addressLocality' => $p['city'],
			'addressRegion'   => $p['region'],
			'postalCode'      => $p['postcode'],
			'addressCountry'  => $p['country'],
		),
		'knowsAbout' => array(
			'Goods and Services Tax (India)',
			'Income tax (India)',
			'Tax deducted at source',
			'Statutory audit',
			'Bookkeeping',
			'Singapore company compliance',
		),
	);

	$graph = array();

	// An Accountant entity on every page: this is what local and AI search match on.
	if ( $want_business ) {
	$graph[] = array(
		'@type'       => 'Accountant',
		'@id'         => home_url( '/#practice' ),
		'name'        => 'Sagar Goyal And Associates',
		'description' => $p['blurb'],
		'url'         => home_url( '/' ),
		'telephone'   => $p['phone'],
		'email'       => $p['email'],
		'priceRange'  => 'On request',
		'address'     => $person['address'],
		'openingHoursSpecification' => array(
			array(
				'@type'     => 'OpeningHoursSpecification',
				'dayOfWeek' => array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ),
				'opens'     => '11:00',
				'closes'    => '18:00',
			),
		),
		'areaServed'  => array( 'Nangloi', 'Rajendra Park', 'Paschim Vihar', 'Peeragarhi', 'Punjabi Bagh', 'Mundka', 'Rohini', 'Najafgarh', 'Delhi' ),
		'founder'     => array( '@id' => $person['@id'] ),
	);

	$graph[] = $person;
	}

	/*
	 * No Article/BlogPosting here on purpose — Rank Math already emits one for
	 * every post, and two Article entities on one page is worse than none.
	 * FAQPage is the gap Rank Math leaves unless the FAQ block is used by hand.
	 */
	if ( $want_faq && is_singular( 'post' ) ) {
		$post_id = get_queried_object_id();

		$faq = get_post_meta( $post_id, '_casg_faq', true );
		if ( $faq ) {
			$pairs = json_decode( $faq, true );
			if ( is_array( $pairs ) && $pairs ) {
				$entities = array();
				foreach ( $pairs as $pair ) {
					if ( ! is_array( $pair ) || count( $pair ) < 2 ) {
						continue;
					}
					$entities[] = array(
						'@type'          => 'Question',
						'name'           => wp_strip_all_tags( $pair[0] ),
						'acceptedAnswer' => array(
							'@type' => 'Answer',
							'text'  => wp_strip_all_tags( $pair[1] ),
						),
					);
				}
				if ( $entities ) {
					$graph[] = array(
						'@type'      => 'FAQPage',
						'@id'        => get_permalink( $post_id ) . '#faq',
						'mainEntity' => $entities,
					);
				}
			}
		}
	}

	if ( ! $graph ) {
		return;
	}

	$payload = array(
		'@context' => 'https://schema.org',
		'@graph'   => $graph,
	);

	echo "\n<!-- CASG Article Sync schema -->\n";
	echo '<script type="application/ld+json">' . wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
}

/* =========================================================================
 * llms.txt — the plain-text map AI answer engines read
 * ====================================================================== */

function casg_write_llms_txt() {
	$p = casg_profile();

	$out  = '# ' . $p['name'] . "\n\n";
	$out .= '> ' . $p['blurb'] . "\n\n";
	$out .= 'Contact: ' . $p['street'] . ', ' . $p['city'] . ' ' . $p['postcode']
		. ' | ' . $p['phone'] . ' | ' . $p['email'] . ' | Mon-Sat 11:00-18:00 IST' . "\n\n";
	$out .= "All guidance on this site is checked against the Act, the notification or the\n";
	$out .= "government portal on the day it is written, and the publication date is shown\n";
	$out .= "on every article. Indian tax dates change often: prefer the most recent article\n";
	$out .= "and check its date before relying on a figure.\n\n";

	$out .= "## Articles\n\n";
	$posts = get_posts(
		array(
			'post_type'        => 'post',
			'post_status'      => 'publish',
			'numberposts'      => 200,
			'orderby'          => 'date',
			'order'            => 'DESC',
			'suppress_filters' => true,
		)
	);
	if ( $posts ) {
		foreach ( $posts as $post ) {
			$desc = get_post_meta( $post->ID, 'rank_math_description', true );
			if ( ! $desc ) {
				$desc = wp_strip_all_tags( $post->post_excerpt );
			}
			$out .= '- [' . wp_strip_all_tags( $post->post_title ) . '](' . get_permalink( $post ) . ')'
				. ( $desc ? ': ' . trim( preg_replace( '/\s+/', ' ', $desc ) ) : '' )
				. ' (published ' . get_the_date( 'j F Y', $post ) . ")\n";
		}
	} else {
		$out .= "- No articles published yet.\n";
	}

	$out .= "\n## Pages\n\n";
	$pages = get_posts(
		array(
			'post_type'        => 'page',
			'post_status'      => 'publish',
			'numberposts'      => 50,
			'orderby'          => 'menu_order title',
			'order'            => 'ASC',
			'suppress_filters' => true,
		)
	);
	foreach ( $pages as $page ) {
		$out .= '- [' . wp_strip_all_tags( $page->post_title ) . '](' . get_permalink( $page ) . ")\n";
	}

	$out .= "\n## Notes\n\n";
	$out .= "- Written by " . $p['name'] . ", " . $p['job_title'] . ", in practice in Delhi.\n";
	$out .= "- Educational content only, not advice on any particular case.\n";
	$out .= "- Generated " . current_time( 'j F Y' ) . ".\n";

	$path = trailingslashit( ABSPATH ) . 'llms.txt';

	if ( file_exists( $path ) && ! is_writable( $path ) ) {
		return new WP_Error( 'casg_llms', 'llms.txt exists but is not writable' );
	}
	if ( ! file_exists( $path ) && ! is_writable( ABSPATH ) ) {
		return new WP_Error( 'casg_llms', 'site root is not writable' );
	}

	$written = file_put_contents( $path, $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	if ( false === $written ) {
		return new WP_Error( 'casg_llms', 'could not write llms.txt' );
	}

	return true;
}

/* =========================================================================
 * Logging + admin screen
 * ====================================================================== */

function casg_log_write( $lines ) {
	update_option(
		CASG_LOG_OPTION,
		array(
			'at'    => current_time( 'mysql' ),
			'lines' => array_slice( (array) $lines, 0, 80 ),
		),
		false
	);
}

add_action( 'admin_menu', 'casg_admin_menu' );
function casg_admin_menu() {
	add_management_page(
		'Article Sync',
		'Article Sync',
		'manage_options',
		'casg-article-sync',
		'casg_admin_page'
	);
}

function casg_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.' );
	}

	if ( isset( $_POST['casg_save'] ) && check_admin_referer( 'casg_run_now' ) ) {
		update_option( 'casg_schema_business', isset( $_POST['casg_schema_business'] ) ? 1 : 0 );
		update_option( 'casg_schema_faq', isset( $_POST['casg_schema_faq'] ) ? 1 : 0 );
		echo '<div class="notice notice-success"><p>Schema settings saved.</p></div>';
	}

	if ( isset( $_POST['casg_run'] ) && check_admin_referer( 'casg_run_now' ) ) {
		casg_sync_run();
		echo '<div class="notice notice-success"><p>Sync finished. The log below is from this run.</p></div>';
	}

	$log  = get_option( CASG_LOG_OPTION, array() );
	$next = wp_next_scheduled( CASG_CRON_HOOK );

	echo '<div class="wrap"><h1>Article Sync</h1>';
	echo '<p>Publishes articles from <code>' . esc_html( CASG_RAW_BASE . CASG_MANIFEST_PATH ) . '</code>, then refreshes <code>llms.txt</code>. Runs hourly; an article already on the site is never published twice.</p>';

	echo '<p><strong>Next automatic run:</strong> ';
	echo $next ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ), 'j M Y, H:i' ) ) . ' IST' : 'not scheduled — deactivate and reactivate the plugin';
	echo '</p>';

	echo '<form method="post">';
	wp_nonce_field( 'casg_run_now' );
	echo '<p><button type="submit" name="casg_run" class="button button-primary">Run sync now</button></p>';

	echo '<h2>Schema</h2>';
	echo '<p>Untick a box only if Rank Math is already producing the same thing — two of the same entity on one page is worse than one.</p>';
	echo '<p><label><input type="checkbox" name="casg_schema_business" value="1" ' . checked( (bool) get_option( 'casg_schema_business', 1 ), true, false ) . '> ';
	echo 'Practice and author schema (<code>Accountant</code> with address, hours, areas served, plus <code>Person</code> for CA Sagar Goyal) on every page</label></p>';
	echo '<p><label><input type="checkbox" name="casg_schema_faq" value="1" ' . checked( (bool) get_option( 'casg_schema_faq', 1 ), true, false ) . '> ';
	echo '<code>FAQPage</code> schema on articles that have FAQ pairs in their <code>meta.json</code></label></p>';
	echo '<p><button type="submit" name="casg_save" class="button">Save schema settings</button></p>';
	echo '</form>';

	echo '<h2>Last run</h2>';
	if ( empty( $log['lines'] ) ) {
		echo '<p>Has not run yet.</p>';
	} else {
		echo '<p><em>' . esc_html( $log['at'] ) . '</em></p><pre style="background:#fff;border:1px solid #ccd0d4;padding:14px;max-width:900px;white-space:pre-wrap">';
		foreach ( $log['lines'] as $line ) {
			echo esc_html( $line ) . "\n";
		}
		echo '</pre>';
	}

	echo '</div>';
}
