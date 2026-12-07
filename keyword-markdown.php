<?php
/**
 * Markdown-style text styling for Article Keyword term names.
 *
 * Editors type a small subset of markdown into a keyword's name in the admin:
 *
 *   *italic*  or  _italic_     -> <em>
 *   **bold**  or  __bold__     -> <strong>
 *   ***bold italic***          -> <strong><em>
 *   ++underline++              -> <u>   (markdown has no underline; ++ is the common extension)
 *   ~~strikethrough~~          -> <s>
 *   \*  \_  \~  \+  \\         -> a literal character
 *
 * The admin keeps showing the raw markdown. On the front end:
 *   - The keyword name is plain text (markdown stripped) everywhere by default, so no stray
 *     asterisks show up in page titles, Yoast meta/schema, breadcrumbs, dropdowns, etc.
 *   - Where keywords are shown as visible text in the page, it's rendered as HTML styling:
 *     the "Display Article Keywords" WPCode snippet (via jcs_keyword_html()), keyword archive
 *     headings, and term link lists.
 *
 * @package mandala-kadence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const JCS_KEYWORD_TAXONOMY = 'article-keyword';

/**
 * Convert keyword markdown to HTML (or to plain text).
 *
 * @param string $text  Raw term name, possibly containing markdown.
 * @param bool   $plain True to strip the markdown instead of converting it.
 * @return string HTML-escaped string (with styling tags when $plain is false).
 */
function jcs_keyword_markdown( $text, $plain = false ) {
	$text = (string) $text;

	// Protect backslash-escaped characters with placeholders.
	$escapes = array();
	$text    = preg_replace_callback(
		'/\\\\([\\\\*_~+])/',
		function ( $m ) use ( &$escapes ) {
			$escapes[] = $m[1];
			return "\x1A" . ( count( $escapes ) - 1 ) . "\x1A";
		},
		$text
	);

	$text = esc_html( $text );

	// Content must not start or end with whitespace, like CommonMark.
	$inner = '(?!\s)(.+?)(?<!\s)';
	$rules = array(
		'/\*\*\*' . $inner . '\*\*\*/u'               => array( '<strong><em>', '</em></strong>' ),
		'/\*\*' . $inner . '\*\*/u'                   => array( '<strong>', '</strong>' ),
		'/(?<![\p{L}\p{N}])__' . $inner . '__(?![\p{L}\p{N}])/u' => array( '<strong>', '</strong>' ),
		'/~~' . $inner . '~~/u'                       => array( '<s>', '</s>' ),
		'/\+\+' . $inner . '\+\+/u'                   => array( '<u>', '</u>' ),
		'/\*' . $inner . '\*/u'                       => array( '<em>', '</em>' ),
		'/(?<![\p{L}\p{N}])_' . $inner . '_(?![\p{L}\p{N}])/u' => array( '<em>', '</em>' ),
	);
	foreach ( $rules as $pattern => $tags ) {
		$text = preg_replace( $pattern, $plain ? '$1' : $tags[0] . '$1' . $tags[1], $text );
	}

	// Restore escaped characters as literals.
	return preg_replace_callback(
		"/\x1A(\d+)\x1A/",
		function ( $m ) use ( $escapes ) {
			return esc_html( $escapes[ (int) $m[1] ] );
		},
		$text
	);
}

/**
 * Plain-text (unescaped) version of a keyword name, markdown removed.
 *
 * @param string $text Raw term name.
 * @return string
 */
function jcs_keyword_plain( $text ) {
	return html_entity_decode( jcs_keyword_markdown( $text, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

/**
 * Registry of raw (markdown) names, keyed by term ID and by plain name, for terms whose
 * name was stripped during this request.
 *
 * @param WP_Term|null $term  Term to record (before stripping).
 * @param string|null  $plain The stripped name to index it under.
 * @return array{by_id: array<int,string>, by_plain: array<string,string>}
 */
function jcs_keyword_registry( $term = null, $plain = null ) {
	static $registry = array(
		'by_id'    => array(),
		'by_plain' => array(),
	);
	if ( $term && ! isset( $registry['by_id'][ $term->term_id ] ) ) {
		$registry['by_id'][ $term->term_id ] = $term->name;
		$registry['by_plain'][ $plain ]      = $term->name;
	}
	return $registry;
}

/**
 * Styled HTML for a keyword, for use in templates and snippets.
 *
 * @param WP_Term|int|string $term Term object, term ID, or raw name.
 * @return string Safe HTML.
 */
function jcs_keyword_html( $term ) {
	if ( is_string( $term ) && ! is_numeric( $term ) ) {
		return jcs_keyword_markdown( $term );
	}
	$id       = $term instanceof WP_Term ? $term->term_id : (int) $term;
	$registry = jcs_keyword_registry();
	if ( isset( $registry['by_id'][ $id ] ) ) {
		return jcs_keyword_markdown( $registry['by_id'][ $id ] );
	}
	$name = $term instanceof WP_Term ? $term->name : get_term_field( 'name', $id, JCS_KEYWORD_TAXONOMY, 'raw' );
	return is_wp_error( $name ) ? '' : jcs_keyword_markdown( $name );
}

/**
 * Whether this request is a public front-end view (not the admin, admin-ajax, or a
 * REST request made for editing).
 *
 * @return bool
 */
function jcs_keyword_is_frontend() {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return false;
	}
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		// Only the Kadence query loop's front-end refresh; leave editor/API requests raw.
		return jcs_keyword_is_kadence_query_route( $GLOBALS['wp']->query_vars['rest_route'] ?? '' );
	}
	return true;
}

/**
 * Whether a REST route is the Kadence query loop refresh (/wp/v2/kadence_query/query).
 *
 * @param string $route REST route.
 * @return bool
 */
function jcs_keyword_is_kadence_query_route( $route ) {
	return (bool) preg_match( '#^/wp/v2/kadence_query/query/?$#', (string) $route );
}

/*
 * Front end: strip markdown from keyword names wherever WordPress hands out the term.
 * Covers get_term(), get_terms(), get_the_terms(), ACF taxonomy fields, Yoast, etc.
 */
add_filter(
	'get_' . JCS_KEYWORD_TAXONOMY,
	function ( $term ) {
		if ( ! ( $term instanceof WP_Term ) || ! jcs_keyword_is_frontend() ) {
			return $term;
		}
		$registry = jcs_keyword_registry();
		if ( isset( $registry['by_id'][ $term->term_id ] ) ) {
			// Already recorded this request; the name may already be stripped.
			$term->name = jcs_keyword_plain( $registry['by_id'][ $term->term_id ] );
			return $term;
		}
		$plain = jcs_keyword_plain( $term->name );
		jcs_keyword_registry( $term, $plain );
		$term->name = $plain;
		return $term;
	}
);

/* Keyword archive heading: styled. */
add_filter(
	'get_the_archive_title',
	function ( $title ) {
		if ( ! is_tax( JCS_KEYWORD_TAXONOMY ) ) {
			return $title;
		}
		$term = get_queried_object();
		if ( ! ( $term instanceof WP_Term ) ) {
			return $title;
		}
		$plain = $term->name;
		$html  = jcs_keyword_html( $term );
		foreach ( array( esc_html( $plain ), $plain ) as $needle ) {
			if ( '' !== $needle && false !== strpos( $title, $needle ) ) {
				return str_replace( $needle, $html, $title );
			}
		}
		return $title;
	},
	99
);

/* Term link lists (get_the_term_list / Kadence entry taxonomies): styled. */
add_filter(
	'term_links-' . JCS_KEYWORD_TAXONOMY,
	function ( $links ) {
		if ( ! jcs_keyword_is_frontend() ) {
			return $links;
		}
		$by_plain = jcs_keyword_registry()['by_plain'];
		return array_map(
			function ( $link ) use ( $by_plain ) {
				return preg_replace_callback(
					'/>([^<]*)<\/a>/',
					function ( $m ) use ( $by_plain ) {
						$plain = html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
						return isset( $by_plain[ $plain ] ) ? '>' . jcs_keyword_markdown( $by_plain[ $plain ] ) . '</a>' : $m[0];
					},
					$link
				);
			},
			$links
		);
	}
);

/*
 * Yoast breadcrumbs come from its indexable table, which stores the raw name
 * (built when the keyword is saved in the admin), so strip them here.
 */
add_filter(
	'wpseo_breadcrumb_links',
	function ( $links ) {
		foreach ( $links as &$link ) {
			if ( isset( $link['text'] ) ) {
				$link['text'] = jcs_keyword_plain( $link['text'] );
			}
		}
		return $links;
	}
);

/*
 * Kadence query filter dropdowns: <option> can't hold styling, and its labels come from
 * Kadence's facet index (raw names), so strip markdown from option text. Applies to the
 * initial render and to the REST refresh when a filter changes.
 */
function jcs_keyword_strip_options( $html ) {
	return preg_replace_callback(
		'/(<option\b[^>]*>)([^<]*)(<\/option>)/',
		function ( $m ) {
			$raw = html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return $m[1] . jcs_keyword_markdown( $raw, true ) . $m[3];
		},
		$html
	);
}

add_filter(
	'render_block_kadence/query-filter',
	function ( $html, $block ) {
		return ( isset( $block['attrs']['taxonomy'] ) && JCS_KEYWORD_TAXONOMY === $block['attrs']['taxonomy'] )
			? jcs_keyword_strip_options( $html )
			: $html;
	},
	10,
	2
);

add_filter(
	'rest_post_dispatch',
	function ( $response, $server, $request ) {
		if ( ! jcs_keyword_is_kadence_query_route( $request->get_route() ) || ! ( $response instanceof WP_REST_Response ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( is_array( $data ) && ! empty( $data['filters'] ) && is_array( $data['filters'] ) ) {
			foreach ( $data['filters'] as $id => $filter_html ) {
				if ( is_string( $filter_html ) ) {
					$data['filters'][ $id ] = jcs_keyword_strip_options( $filter_html );
				}
			}
			$response->set_data( $data );
		}
		return $response;
	},
	10,
	3
);
