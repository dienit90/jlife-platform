<?php
/**
 * Clickable links in plain-text reflections (#312). Display only: the stored
 * text is never changed, and editing stays plain text. Only full http:// and
 * https:// URLs become links, either bare or written as [label](URL); nothing
 * else (www., mailto:, javascript:, raw HTML, other Markdown) is ever treated
 * as markup. Nothing is fetched, previewed or tracked.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * Longest [label] read as a link label, so unclosed or huge input stays cheap.
 */
const JLIFE_CHALLENGES_LINK_LABEL_MAX = 300;

/**
 * Escape plain text for HTML and turn its http(s) links into anchors.
 *
 * Two forms are linked, and nothing else:
 * - [label](URL), a narrow Markdown-style exception the owner approved on
 *   2026-12-01 (#312 first said "no Markdown"). The label is one line of 1–300
 *   characters with no square brackets, shown as escaped plain text and never
 *   linked again; the URL is a full http(s) URL with no spaces, quotes or
 *   angle brackets, and may hold balanced (one-level) parentheses. When the
 *   form does not match, or the label is blank or the URL has no host, the
 *   text is left as typed and only the bare-URL rule below applies to it.
 * - A bare http(s) URL. Sentence punctuation after it (and a closing bracket
 *   or quote it did not open) stays in the text.
 *
 * The raw text is split, then every text piece goes through esc_html() and
 * every URL through esc_url() limited to http/https, so each character is
 * escaped exactly once. Line breaks are kept as they are, for the
 * white-space:pre-wrap renderers.
 *
 * @param string $text Raw stored text.
 * @return string Escaped HTML.
 */
function jlife_challenges_linkify_text( $text ) {
	$text  = (string) $text;
	$url   = 'https?://(?:[^\s()<>"`]++|\([^\s()<>"`]*+\))++';
	$parts = preg_split( '~\[([^\[\]\r\n]{1,' . JLIFE_CHALLENGES_LINK_LABEL_MAX . '}+)\]\((' . $url . ')\)~iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
	if ( ! is_array( $parts ) ) {
		return jlife_challenges_linkify_bare( $text );
	}
	$out   = '';
	$count = count( $parts );
	for ( $i = 0; $i < $count; $i += 3 ) {
		$out .= jlife_challenges_linkify_bare( $parts[ $i ] );
		if ( ! isset( $parts[ $i + 2 ] ) ) {
			break;
		}
		$label = $parts[ $i + 1 ];
		$href  = '' !== trim( $label ) ? jlife_challenges_linkify_href( $parts[ $i + 2 ] ) : '';
		$out  .= '' !== $href
			? jlife_challenges_linkify_anchor( $href, esc_html( $label ) )
			: jlife_challenges_linkify_bare( '[' . $label . '](' . $parts[ $i + 2 ] . ')' );
	}
	return $out;
}

/**
 * Escape plain text and link its bare http(s) URLs.
 *
 * @param string $text Raw text.
 * @return string Escaped HTML.
 */
function jlife_challenges_linkify_bare( $text ) {
	$parts = preg_split( '~(?<![\w/])(https?://[^\s<>"`]+)~iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
	if ( ! is_array( $parts ) ) {
		return esc_html( $text ); // Invalid UTF-8: no links, still safe.
	}
	$out = '';
	foreach ( $parts as $i => $part ) {
		if ( 0 === $i % 2 ) {
			$out .= esc_html( $part );
			continue;
		}
		list( $url, $tail ) = jlife_challenges_linkify_trim( $part );
		$href               = jlife_challenges_linkify_href( $url );
		$out               .= '' !== $href ? jlife_challenges_linkify_anchor( $href, esc_html( $url ) ) . esc_html( $tail ) : esc_html( $part );
	}
	return $out;
}

/**
 * The escaped href for a URL, or '' when it is not a full http(s) URL with a host.
 *
 * @param string $url Raw URL.
 * @return string
 */
function jlife_challenges_linkify_href( $url ) {
	return preg_match( '~^https?://[^/?#.:]~i', $url ) ? esc_url( $url, array( 'http', 'https' ) ) : '';
}

/**
 * The link markup.
 *
 * @param string $href Escaped href.
 * @param string $html Escaped link text.
 * @return string
 */
function jlife_challenges_linkify_anchor( $href, $html ) {
	return '<a href="' . $href . '" target="_blank" rel="noopener noreferrer" class="jl-link">' . $html . '</a>';
}

/**
 * Split trailing sentence punctuation off a matched URL.
 *
 * @param string $url Matched URL.
 * @return string[] The URL and the punctuation that follows it.
 */
function jlife_challenges_linkify_trim( $url ) {
	// Byte offsets and running counts keep this linear on long punctuation runs.
	$end   = strlen( $url );
	$wide  = array( '’', '”', '»', '…' );
	$extra = array();
	foreach ( array(
		')' => '(',
		']' => '[',
		'}' => '{',
	) as $close => $open ) {
		$extra[ $close ] = substr_count( $url, $close ) - substr_count( $url, $open ); // Closers not opened inside the URL.
	}
	while ( $end > 0 ) {
		$cut = 0;
		foreach ( $wide as $mark ) {
			$n = strlen( $mark );
			if ( $end >= $n && 0 === substr_compare( $url, $mark, $end - $n, $n ) ) {
				$cut = $n;
				break;
			}
		}
		if ( ! $cut ) {
			$last = $url[ $end - 1 ];
			if ( false !== strpos( '.,;:!?\'', $last ) ) {
				$cut = 1;
			} elseif ( isset( $extra[ $last ] ) && $extra[ $last ] > 0 ) {
				$cut = 1;
				--$extra[ $last ];
			}
		}
		if ( ! $cut ) {
			break;
		}
		$end -= $cut;
	}
	return array( substr( $url, 0, $end ), substr( $url, $end ) );
}
