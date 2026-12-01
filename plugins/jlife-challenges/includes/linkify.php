<?php
/**
 * Clickable links in plain-text reflections (#312). Display only: the stored
 * text is never changed, and editing stays plain text. Only full http:// and
 * https:// URLs become links; nothing else (www., mailto:, javascript:, raw
 * HTML) is ever treated as markup. Nothing is fetched, previewed or tracked.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * Escape plain text for HTML and turn the http(s) URLs in it into links.
 *
 * The raw text is split on a strict http(s) pattern; every text piece goes
 * through esc_html() and every URL through esc_url() limited to http/https,
 * so each character is escaped exactly once. Sentence punctuation after a URL
 * (and a closing bracket or quote it did not open) stays in the text. Line
 * breaks are kept as they are, for the white-space:pre-wrap renderers.
 *
 * @param string $text Raw stored text.
 * @return string Escaped HTML.
 */
function jlife_challenges_linkify_text( $text ) {
	$text  = (string) $text;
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
		$href               = preg_match( '~^https?://[^/?#.:]~i', $url ) ? esc_url( $url, array( 'http', 'https' ) ) : '';
		$out               .= '' !== $href
			? '<a href="' . $href . '" target="_blank" rel="noopener noreferrer" class="jl-link">' . esc_html( $url ) . '</a>' . esc_html( $tail )
			: esc_html( $part );
	}
	return $out;
}

/**
 * Split trailing sentence punctuation off a matched URL.
 *
 * @param string $url Matched URL.
 * @return string[] The URL and the punctuation that follows it.
 */
function jlife_challenges_linkify_trim( $url ) {
	$tail  = '';
	$pairs = array(
		')' => '(',
		']' => '[',
		'}' => '{',
	);
	while ( '' !== $url ) {
		$last = mb_substr( $url, -1, 1, 'UTF-8' );
		if ( false !== mb_strpos( '.,;:!?\'’”»…', $last, 0, 'UTF-8' ) ) {
			$trim = true;
		} elseif ( isset( $pairs[ $last ] ) ) {
			$trim = substr_count( $url, $last ) > substr_count( $url, $pairs[ $last ] );
		} else {
			$trim = false;
		}
		if ( ! $trim ) {
			break;
		}
		$tail = $last . $tail;
		$url  = mb_substr( $url, 0, -1, 'UTF-8' );
	}
	return array( $url, $tail );
}
