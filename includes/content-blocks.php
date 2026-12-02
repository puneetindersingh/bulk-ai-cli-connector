<?php
/**
 * Block editor and classic editor pages: their text as nodes (2.8.0).
 *
 *   GET  /content              also lists `nodes` for a block or classic page
 *   POST /content updates[]    changes the nodes named ({el: "block:<path>", setting, value})
 *   POST /content/replace      with scope=text, replaces visible text only
 *
 * A block page lists each heading, paragraph, list item, button, quote,
 * caption, table cell, details summary and accordion title as a node, with the
 * alt text of images, the link of buttons and the level of headings. A classic
 * page (and a classic block among blocks) lists its paragraphs, headings, list
 * items, table cells and image alt texts.
 *
 * Nothing is rebuilt. Each new value is put in place of the old one at its
 * exact position in the stored post content, so every other byte stays as it
 * was: block comments and their attributes, classes, other blocks, spacing.
 * Two checks guard that promise. The block scanner here reads the page with
 * the same rules as WordPress's own parse_blocks() and must agree with it to
 * the byte, or no nodes are offered. After an edit the page must read back
 * with the same blocks, the same attributes and the same text everywhere the
 * request did not touch, or nothing is written.
 */

if (!defined('ABSPATH')) exit;

/** The largest post content read for nodes, in bytes. */
function bulkseme_blk_max_bytes() {
    return 4194304;
}

/** HTML elements allowed inside one node's text: inline markup only. */
function bulkseme_blk_phrasing() {
    static $set = null;
    if ($set === null) {
        $set = array_fill_keys(['a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'font', 'i', 'img', 'ins', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr'], true);
    }
    return $set;
}

/** HTML elements that never have a closing tag. */
function bulkseme_blk_void() {
    static $set = null;
    if ($set === null) {
        $set = array_fill_keys(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr', 'param', 'keygen'], true);
    }
    return $set;
}

/** HTML elements whose content a browser reads as raw text, not as tags. */
function bulkseme_blk_rawtext() {
    static $set = null;
    if ($set === null) {
        $set = array_fill_keys(['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript', 'plaintext'], true);
    }
    return $set;
}

// ---- Reading HTML ----------------------------------------------------------

/**
 * Where $needle first occurs in $html between $from and $to, or false. Unlike
 * strpos() it never reads past $to, so reading one block of a long page never
 * costs a search through the rest of the page.
 */
function bulkseme_blk_find($html, $needle, $from, $to) {
    $len = strlen($needle);
    while ($from < $to) {
        $from += strcspn($html, $needle[0], $from, $to - $from);
        if ($from + $len > $to) {
            return false;
        }
        if (substr_compare($html, $needle, $from, $len) === 0) {
            return $from;
        }
        $from++;
    }
    return false;
}

/**
 * The tag or comment that starts at $at (a "<"), read the way a browser reads
 * it: quoted and unquoted attribute values, a self-closing slash. False when
 * the "<" starts neither (a browser shows it as text). Null when the rest of
 * the HTML cannot be read with certainty: an unclosed comment, quote or tag.
 *
 * A tag is ['t' => 'open'|'close', 's' => start, 'e' => end, 'n' => lower-case
 * name, 'ne' => end of the name, 'self' => bool, 'a' => [name => ['ne' => end
 * of the name, 'v' => [value start, value end, quote character or ''] or null]]].
 */
function bulkseme_blk_tag_at($html, $at, $to) {
    $next = $at + 1 < $to ? $html[$at + 1] : '';
    if ($next === '!' || $next === '?') {
        if ($next === '!' && $at + 4 <= $to && substr($html, $at, 4) === '<!--') {
            // Where a browser ends a comment: "<!-->" and "<!--->" end at once, and "--!>" ends one as "-->" does.
            $b = $at + 4;
            if ($b < $to && $html[$b] === '>') {
                return ['t' => 'comment', 's' => $at, 'e' => $b + 1];
            }
            if ($b + 1 < $to && $html[$b] === '-' && $html[$b + 1] === '>') {
                return ['t' => 'comment', 's' => $at, 'e' => $b + 2];
            }
            $end  = bulkseme_blk_find($html, '-->', $b, $to);
            $bang = bulkseme_blk_find($html, '--!>', $b, $end === false ? $to : $end + 3);
            if ($bang !== false && ($end === false || $bang < $end)) {
                return ['t' => 'comment', 's' => $at, 'e' => $bang + 4];
            }
            if ($end === false) {
                return null;
            }
            return ['t' => 'comment', 's' => $at, 'e' => $end + 3];
        }
        // A doctype, CDATA or processing instruction: a browser skips it up to the next ">".
        $end = bulkseme_blk_find($html, '>', $at, $to);
        if ($end === false) {
            return null;
        }
        return ['t' => 'comment', 's' => $at, 'e' => $end + 1];
    }
    $close = $next === '/';
    $ns    = $at + ($close ? 2 : 1);
    if ($ns >= $to || !ctype_alpha($html[$ns])) {
        // "</" without a letter after it is not text to a browser either; it is not worth guessing.
        return $close ? null : false;
    }
    $ws    = " \t\n\r\f";
    $nl    = strcspn($html, $ws . '/>', $ns, $to - $ns);
    $name  = strtolower(substr($html, $ns, $nl));
    $p     = $ns + $nl;
    $tag   = ['t' => $close ? 'close' : 'open', 's' => $at, 'n' => $name, 'ne' => $p, 'self' => false, 'a' => []];
    while (true) {
        $p += strspn($html, $ws . '/', $p, max(0, $to - $p));
        if ($p >= $to) {
            return null;
        }
        if ($html[$p] === '>') {
            $tag['self'] = $html[$p - 1] === '/';
            $tag['e']    = $p + 1;
            return $tag;
        }
        $start = $p;
        $p++;
        $p    += strcspn($html, $ws . '/>=', $p, max(0, $to - $p));
        $aname = strtolower(substr($html, $start, $p - $start));
        $ane   = $p;
        $p    += strspn($html, $ws, $p, max(0, $to - $p));
        $val   = null;
        if ($p < $to && $html[$p] === '=') {
            $p++;
            $p += strspn($html, $ws, $p, max(0, $to - $p));
            if ($p >= $to) {
                return null;
            }
            $q = $html[$p];
            if ($q === '"' || $q === "'") {
                $end = bulkseme_blk_find($html, $q, $p + 1, $to);
                if ($end === false) {
                    return null;
                }
                $val = [$p + 1, $end, $q];
                $p   = $end + 1;
            } else {
                $vl  = strcspn($html, $ws . '>', $p, $to - $p);
                $val = [$p, $p + $vl, ''];
                $p  += $vl;
            }
        } else {
            $p = $ane;
        }
        if (!array_key_exists($aname, $tag['a'])) {
            // A browser keeps the first of two attributes with the same name.
            $tag['a'][$aname] = ['ne' => $ane, 'v' => $val];
        }
    }
}

/**
 * The next token of the HTML at $pos, which then moves past it; null at $to.
 * Text is ['t' => 'text', 's' => start, 'e' => end], with 'lt' => true for a
 * "<" that starts no tag; tags and comments come from bulkseme_blk_tag_at().
 * The content of a raw-text element (script, style, textarea...) is never read
 * as tags: its open tag carries 'raw_end', where that content ends, and the
 * cursor moves there. False when the HTML cannot be read with certainty.
 * Nothing is kept between calls, so a large page costs no more memory to read
 * than a small one.
 */
function bulkseme_blk_next($html, &$pos, $to) {
    if ($pos >= $to) {
        return null;
    }
    $lt = $pos + strcspn($html, '<', $pos, $to - $pos);
    if ($lt >= $to) {
        $tok = ['t' => 'text', 's' => $pos, 'e' => $to];
        $pos = $to;
        return $tok;
    }
    if ($lt > $pos) {
        $tok = ['t' => 'text', 's' => $pos, 'e' => $lt];
        $pos = $lt;
        return $tok;
    }
    $tok = bulkseme_blk_tag_at($html, $lt, $to);
    if ($tok === null) {
        return false;
    }
    if ($tok === false) {
        $pos = $lt + 1;
        return ['t' => 'text', 's' => $lt, 'e' => $lt + 1, 'lt' => true];
    }
    $pos = $tok['e'];
    $raw = bulkseme_blk_rawtext();
    if ($tok['t'] === 'open' && isset($raw[$tok['n']])) {
        if ($tok['n'] === 'plaintext') {
            return false; // a browser reads everything after it as text, to the end of the page
        }
        // Where a browser ends the raw text: a script by the HTML spec's script states, the others at the
        // first "</name" followed by a space, "/" or ">". Looked for only up to $to.
        $close = $tok['n'] === 'script' ? bulkseme_blk_script_end($html, $pos, $to) : bulkseme_blk_rawtext_end($html, $tok['n'], $pos, $to);
        if ($close === false) {
            return false;
        }
        $tok['raw_end'] = $close;
        $pos            = $close;
    } elseif ($tok['t'] === 'open' && !$tok['self'] && ($tok['n'] === 'svg' || $tok['n'] === 'math')) {
        // Inline SVG and MathML follow other parsing rules; their content is kept whole and never offered.
        $close = bulkseme_blk_foreign_end($html, $tok['n'], $pos, $to);
        if ($close === false) {
            return false;
        }
        $tok['raw_end'] = $close;
        $pos            = $close;
    }
    return $tok;
}

/** True when the HTML at $p is "<name" (or "</name") followed by white space, "/" or ">", in any case. */
function bulkseme_blk_tag_named($html, $p, $to, $name, $closing) {
    $prefix = $closing ? '</' : '<';
    $len    = strlen($prefix) + strlen($name);
    if ($p + $len >= $to || substr_compare($html, $prefix, $p, strlen($prefix)) !== 0 || substr_compare($html, $name, $p + strlen($prefix), strlen($name), true) !== 0) {
        return false;
    }
    return strpos(" \t\n\r\f/>", $html[$p + $len]) !== false;
}

/** Where the raw text of a style, textarea, title or other raw-text element ends: its first closing tag. */
function bulkseme_blk_rawtext_end($html, $name, $from, $to) {
    $find = $from;
    while (($close = bulkseme_blk_find($html, '</', $find, $to)) !== false) {
        if (bulkseme_blk_tag_named($html, $close, $to, $name, true)) {
            return $close;
        }
        $find = $close + 2;
    }
    return false;
}

/**
 * Where a script's content ends, as a browser reads it (the HTML spec's script
 * data states). "</script" ends it, except after "<!--" and then "<script"
 * inside the script (the "double escaped" state an old document.write snippet
 * uses), where the next "</script" only steps back out; "-->" leaves either.
 */
function bulkseme_blk_script_end($html, $from, $to) {
    $state = 0; // 0 script data, 1 escaped (after "<!--"), 2 double escaped (after "<script" within that)
    $p     = $from;
    while ($p < $to) {
        $p += strcspn($html, '<-', $p, $to - $p);
        if ($p >= $to) {
            return false;
        }
        if ($html[$p] === '-') {
            if ($state !== 0 && $p + 3 <= $to && substr_compare($html, '-->', $p, 3) === 0) {
                $state = 0;
                $p    += 3;
                continue;
            }
            $p++;
            continue;
        }
        if (bulkseme_blk_tag_named($html, $p, $to, 'script', true)) {
            if ($state !== 2) {
                return $p;
            }
            $state = 1;
            $p    += 8;
            continue;
        }
        if ($state === 0 && $p + 4 <= $to && substr_compare($html, '<!--', $p, 4) === 0) {
            $state = 1;
            $p    += 2; // its own "--" may already be the start of "-->"
            continue;
        }
        if ($state === 1 && bulkseme_blk_tag_named($html, $p, $to, 'script', false)) {
            $state = 2;
            $p    += 7;
            continue;
        }
        $p++;
    }
    return false;
}

/**
 * Where an inline svg element ends: its closing tag, read tag by tag so that
 * quoted attributes are honoured. Inside svg a browser follows other rules
 * than in HTML, so anything that could make it end the svg elsewhere, or read
 * what follows differently, makes the answer false and the page is not
 * offered as nodes: a comment, CDATA or other markup declaration; a nested
 * svg or math; an element whose content is raw text in HTML (svg's own title
 * aside); an HTML tag that makes a browser leave svg (p, div, span, b and the
 * like); foreignObject; a title or desc inside another. MathML is not read at
 * all (its rules differ again, and stored pages rarely hold it).
 */
function bulkseme_blk_foreign_end($html, $name, $from, $to) {
    if ($name !== 'svg') {
        return false;
    }
    static $leave = null;
    if ($leave === null) {
        $leave = array_fill_keys(['b', 'big', 'blockquote', 'body', 'br', 'center', 'code', 'dd', 'div', 'dl', 'dt', 'em', 'embed', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'head', 'hr', 'i', 'img', 'li', 'listing', 'menu', 'meta', 'nobr', 'ol', 'p', 'pre', 'ruby', 's', 'small', 'span', 'strong', 'strike', 'sub', 'sup', 'table', 'tt', 'u', 'ul', 'var', 'font', 'foreignobject', 'annotation-xml', 'svg', 'math'], true);
    }
    $raw   = bulkseme_blk_rawtext();
    $point = 0; // inside an svg title or desc, where a browser reads HTML tags by HTML rules
    $p     = $from;
    while ($p < $to) {
        $lt = $p + strcspn($html, '<', $p, $to - $p);
        if ($lt >= $to) {
            return false;
        }
        $t = bulkseme_blk_tag_at($html, $lt, $to);
        if ($t === null || (is_array($t) && $t['t'] === 'comment')) {
            return false;
        }
        if ($t === false) {
            $p = $lt + 1;
            continue;
        }
        $n = $t['n'];
        if ($t['t'] === 'open') {
            if (isset($leave[$n]) || ($n !== 'title' && isset($raw[$n]))) {
                return false;
            }
            if (($n === 'title' || $n === 'desc') && !$t['self']) {
                if ($point > 0) {
                    return false;
                }
                $point++;
            }
        } else {
            if ($n === 'br' || $n === 'p') {
                return false; // "</br>" and "</p>" also make a browser leave svg
            }
            if (($n === 'title' || $n === 'desc') && $point > 0) {
                $point--;
            }
            if ($n === 'svg') {
                return $point === 0 ? $lt : false;
            }
        }
        $p = $t['e'];
    }
    return false;
}

/**
 * Every token of a short piece of HTML, such as one node's value (see
 * bulkseme_blk_next()); the content of a raw-text element comes as a 'raw'
 * token. Null when it cannot be read with certainty or holds more than 20000
 * tokens.
 */
function bulkseme_blk_tokens($html, $from, $to) {
    $out = [];
    $pos = $from;
    while (($t = bulkseme_blk_next($html, $pos, $to)) !== null) {
        if ($t === false || count($out) > 20000) {
            return null;
        }
        $out[] = $t;
        if (isset($t['raw_end']) && $t['raw_end'] > $t['e']) {
            $out[] = ['t' => 'raw', 's' => $t['e'], 'e' => $t['raw_end']];
        }
    }
    return $out;
}

/**
 * Where the element opened by the tag $open ends, when everything inside it is
 * text and inline markup closed in order: ['end' => where its content ends,
 * 'close' => its closing tag]. Null when it holds anything else or is not
 * closed before $to. With $to_end, reaching $to closes it too (a list item
 * whose nested list follows as a block of its own; 'close' is then null).
 * Images inside it are added to $imgs.
 */
function bulkseme_blk_leaf_end($html, array $open, $to, $to_end = false, &$imgs = null) {
    $name  = $open['n'];
    $phr   = bulkseme_blk_phrasing();
    $void  = bulkseme_blk_void();
    $stack = [];
    $found = [];
    $pos   = $open['e'];
    $out   = null;
    while ($out === null) {
        $t = bulkseme_blk_next($html, $pos, $to);
        if ($t === null) {
            if (!$to_end || $stack) {
                return null;
            }
            $out = ['end' => $to, 'close' => null];
            break;
        }
        if ($t === false) {
            return null;
        }
        if ($t['t'] === 'text') {
            if (!empty($t['lt'])) {
                return null;
            }
            continue;
        }
        if ($t['t'] !== 'open' && $t['t'] !== 'close') {
            return null;
        }
        if (!isset($phr[$t['n']])) {
            if ($t['t'] !== 'close' || $stack || $t['n'] !== $name) {
                return null;
            }
            $out = ['end' => $t['s'], 'close' => $t];
            break;
        }
        if ($t['t'] === 'open') {
            if ($t['n'] === 'img') {
                $found[] = $t;
            }
            if (isset($void[$t['n']])) {
                continue;
            }
            if ($t['self']) {
                return null;
            }
            $stack[] = $t['n'];
            continue;
        }
        if ($stack && end($stack) === $t['n']) {
            array_pop($stack);
            continue;
        }
        if ($stack || $t['n'] !== $name) {
            return null;
        }
        $out = ['end' => $t['s'], 'close' => $t];
    }
    if (is_array($imgs)) {
        foreach ($found as $img) {
            $imgs[] = $img;
        }
    }
    return $out;
}

/** An attribute's value as text (entities decoded), or '' when it has none. */
function bulkseme_blk_attr_text($html, array $tok, $attr) {
    if (!isset($tok['a'][$attr]['v'])) {
        return '';
    }
    $v = $tok['a'][$attr]['v'];
    return html_entity_decode(substr($html, $v[0], $v[1] - $v[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** True when a piece of HTML shows any text. */
function bulkseme_blk_has_text($html) {
    // Read with the cursor (linear; script and style content is skipped as raw text), not with
    // wp_strip_all_tags(), whose cost grows with the square of some inputs.
    $html = (string) $html;
    $pos  = 0;
    $to   = strlen($html);
    while (($t = bulkseme_blk_next($html, $pos, $to)) !== null) {
        if ($t === false) {
            return true; // HTML that cannot be read with certainty is taken to show text (a block is then named in skipped_blocks)
        }
        if ($t['t'] === 'text' && trim(html_entity_decode(substr($html, $t['s'], $t['e'] - $t['s']), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\xC2\xA0") !== '') {
            return true;
        }
    }
    return false;
}

// ---- Reading blocks ----------------------------------------------------------

/**
 * True when every block comment on the page ends where WordPress's block
 * parser looks for its end, checked in one pass. That parser's pattern scans
 * from an attribute "{" to the first "}" followed by "-->"; a comment that
 * opens "{" and does not close it at its own "-->" makes it scan on through
 * the rest of the page, once for every such comment, which a page of them
 * turns into minutes of work. Such a page (and one with more than 12000 block
 * comments) is not offered as nodes, and neither parser is run on it.
 */
function bulkseme_blk_comments_sane($doc) {
    $count  = 0;
    $offset = 0;
    $end    = -1;
    $close  = -1;
    while (preg_match('/<!--\s+\/?wp:/', $doc, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
        if (++$count > 12000) {
            return false;
        }
        $at     = $m[0][1];
        $offset = $at + strlen($m[0][0]);
        $head   = [];
        if (preg_match('/\G<!--\s+\/?wp:(?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*\s+(\{)?/', $doc, $head, 0, $at) !== 1 || !isset($head[1])) {
            continue; // no attributes: the parser's try at this comment ends within its name
        }
        $brace = $at + strlen($head[0]) - 1;
        if ($end < $brace) {
            // The first "-->" after the "{". The cursor only moves forward, so the page is read once, and
            // what precedes each "-->" is looked at once however many comments share it.
            $end = strpos($doc, '-->', $brace);
            if ($end === false) {
                return false;
            }
            // That "-->" closes attributes when "}", white space and an optional "/" come before it.
            $p = $end - 1;
            if ($p >= 0 && $doc[$p] === '/') {
                $p--;
            }
            $ws = 0;
            while ($p >= 0 && strpos(" \t\n\r\f\v", $doc[$p]) !== false) {
                $p--;
                $ws++;
            }
            $close = ($ws > 0 && $p >= 0 && $doc[$p] === '}') ? $p : -1;
        }
        if ($close <= $brace) {
            return false;
        }
    }
    return preg_last_error() === PREG_NO_ERROR;
}

/**
 * True when every block comment of the scan is a comment where it stands when
 * the whole page is read as HTML. Each block's own HTML is read on its own,
 * so a script, a style, an attribute or a comment opened in one block and
 * closed in a later one would not be seen; a block comment inside it then is
 * no comment to a browser, and text between would be offered as a node though
 * the browser reads it as script. Such a page is not offered as nodes.
 */
function bulkseme_blk_delimiters_are_comments($doc, array $tree) {
    $want = [];
    $add  = function (array $items) use (&$add, &$want) {
        foreach ($items as $item) {
            if ($item['open'] !== null) {
                $want[$item['open'][0]] = $item['open'][1];
            }
            if ($item['close'] !== null) {
                $want[$item['close'][0]] = $item['close'][1];
            }
            if ($item['inner']) {
                $add($item['inner']);
            }
        }
    };
    $add($tree);
    if (!$want) {
        return true;
    }
    $pos = 0;
    $to  = strlen($doc);
    while (($t = bulkseme_blk_next($doc, $pos, $to)) !== null) {
        if ($t === false) {
            return false;
        }
        if ($t['t'] === 'comment' && isset($want[$t['s']]) && $want[$t['s']] === $t['e'] - $t['s']) {
            unset($want[$t['s']]);
        }
    }
    return !$want;
}

/**
 * Read block markup the way WordPress's own block parser does
 * (WP_Block_Parser), and keep where everything is: each block's opening and
 * closing comment, its attribute JSON, and the stretches of its own HTML
 * between inner blocks (null where an inner block sits, as in innerContent).
 * A classic page is one freeform item.
 *
 * Returns null where WordPress would have to repair the markup (a block left
 * open, a closer with nothing open or for another block, attributes that are
 * not a JSON object): such a page is left to post_content writes.
 */
function bulkseme_blk_scan($doc) {
    $re     = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';
    $len    = strlen($doc);
    $offset = 0;
    $out    = [];
    $stack  = [];
    // WordPress skips a stretch of HTML that PHP's empty() calls empty: no bytes, or the string "0".
    $kept = function ($s, $e) use ($doc) {
        return $e > $s && !($e - $s === 1 && $doc[$s] === '0');
    };
    $free = function ($s, $e) {
        return ['name' => null, 'attrs' => [], 'open' => null, 'attrs_at' => null, 'close' => null, 'content' => [[$s, $e]], 'inner' => []];
    };
    for ($guard = 0; $guard < 100000; $guard++) {
        $m   = [];
        $has = preg_match($re, $doc, $m, PREG_OFFSET_CAPTURE, $offset);
        if ($has === false) {
            return null;
        }
        if ($has === 0) {
            if ($stack) {
                return null;
            }
            if ($offset < $len) {
                $out[] = $free($offset, $len);
            }
            return $out;
        }
        $start     = $m[0][1];
        $tlen      = strlen($m[0][0]);
        $is_closer = isset($m['closer']) && $m['closer'][1] !== -1;
        $is_void   = isset($m['void']) && $m['void'][1] !== -1;
        $ns        = (isset($m['namespace']) && $m['namespace'][1] !== -1) ? $m['namespace'][0] : 'core/';
        $name      = $ns . $m['name'][0];
        $has_attrs = isset($m['attrs']) && $m['attrs'][1] !== -1;
        $attrs     = $has_attrs ? json_decode($m['attrs'][0], true) : [];
        if (!is_array($attrs)) {
            return null;
        }
        $block = ['name' => $name, 'attrs' => $attrs, 'open' => [$start, $tlen], 'attrs_at' => $has_attrs ? [$m['attrs'][1], strlen($m['attrs'][0])] : null, 'close' => null, 'content' => [], 'inner' => []];
        if ($is_void) {
            if (!$stack) {
                if ($start > $offset) {
                    $out[] = $free($offset, $start);
                }
                $out[] = $block;
            } else {
                $top = count($stack) - 1;
                if ($kept($stack[$top]['prev'], $start)) {
                    $stack[$top]['block']['content'][] = [$stack[$top]['prev'], $start];
                }
                $stack[$top]['block']['inner'][]   = $block;
                $stack[$top]['block']['content'][] = null;
                $stack[$top]['prev']               = $start + $tlen;
            }
            $offset = $start + $tlen;
            continue;
        }
        if (!$is_closer) {
            $stack[] = ['block' => $block, 'prev' => $start + $tlen, 'leading' => $start > $offset ? $offset : null, 'start' => $start];
            $offset  = $start + $tlen;
            continue;
        }
        if (!$stack) {
            return null;
        }
        $frame = array_pop($stack);
        if ($frame['block']['name'] !== $name) {
            return null;
        }
        $frame['block']['close'] = [$start, $tlen];
        if (!$stack) {
            if ($kept($frame['prev'], $start)) {
                $frame['block']['content'][] = [$frame['prev'], $start];
            }
            if ($frame['leading'] !== null) {
                $out[] = $free($frame['leading'], $frame['start']);
            }
            $out[] = $frame['block'];
        } else {
            // WordPress keeps the last stretch of a nested block even when it is empty.
            $frame['block']['content'][] = [$frame['prev'], $start];
            $top = count($stack) - 1;
            if ($kept($stack[$top]['prev'], $frame['start'])) {
                $stack[$top]['block']['content'][] = [$stack[$top]['prev'], $frame['start']];
            }
            $stack[$top]['block']['inner'][]   = $frame['block'];
            $stack[$top]['block']['content'][] = null;
            $stack[$top]['prev']               = $start + $tlen;
        }
        $offset = $start + $tlen;
    }
    return null;
}

/** True when the scan holds exactly what parse_blocks() made of the same page. */
function bulkseme_blk_matches_core($doc, array $mine, $core, $depth = 0) {
    if ($depth > 64 || !is_array($core) || count($mine) !== count($core)) {
        return false;
    }
    foreach (array_values($mine) as $i => $item) {
        $c = isset($core[$i]) && is_array($core[$i]) ? $core[$i] : null;
        if ($c === null || !array_key_exists('blockName', $c) || $c['blockName'] !== $item['name']) {
            return false;
        }
        if (!isset($c['attrs']) || !is_array($c['attrs']) || $c['attrs'] !== $item['attrs']) {
            return false;
        }
        $cc = isset($c['innerContent']) && is_array($c['innerContent']) ? array_values($c['innerContent']) : null;
        if ($cc === null || count($cc) !== count($item['content'])) {
            return false;
        }
        foreach ($item['content'] as $k => $range) {
            if ($range === null) {
                if ($cc[$k] !== null) {
                    return false;
                }
            } elseif (!is_string($cc[$k]) || $cc[$k] !== substr($doc, $range[0], $range[1] - $range[0])) {
                return false;
            }
        }
        if (!bulkseme_blk_matches_core($doc, $item['inner'], isset($c['innerBlocks']) ? $c['innerBlocks'] : null, $depth + 1)) {
            return false;
        }
    }
    return true;
}

/**
 * Where each known core block keeps its text, as Gutenberg reads it back (the
 * attribute sources in its block.json). [setting, kind, tags, class]:
 *   text     the first element of those tags, its inner HTML
 *   each     every element of those tags, numbered setting:0, setting:1, ...
 *   li_head  the list item's own text, before a nested list
 *   url, alt the href of the first link, the alt of the first image
 *   tag      the heading's level
 * A block not listed here is not offered as nodes; it is named in skipped_blocks.
 */
function bulkseme_blk_block_map() {
    return [
        'core/paragraph'         => [['content', 'text', ['p']]],
        'core/heading'           => [['content', 'text', ['h1', 'h2', 'h3', 'h4', 'h5', 'h6']], ['level', 'tag']],
        'core/list-item'         => [['content', 'li_head', ['li']]],
        'core/list'              => [['item', 'each', ['li']]],
        'core/quote'             => [['citation', 'text', ['cite']], ['text', 'each', ['p']]],
        'core/pullquote'         => [['content', 'text', ['p']], ['citation', 'text', ['cite']]],
        'core/button'            => [['content', 'text', ['a', 'button']], ['url', 'url', ['a']]],
        'core/image'             => [['alt', 'alt', ['img']], ['caption', 'text', ['figcaption']]],
        'core/media-text'        => [['alt', 'alt', ['img']]],
        'core/table'             => [['cell', 'each', ['th', 'td']], ['caption', 'text', ['figcaption']]],
        'core/details'           => [['summary', 'text', ['summary']]],
        'core/preformatted'      => [['content', 'text', ['pre']]],
        'core/verse'             => [['content', 'text', ['pre']]],
        'core/gallery'           => [['caption', 'text', ['figcaption']]],
        'core/audio'             => [['caption', 'text', ['figcaption']]],
        'core/video'             => [['caption', 'text', ['figcaption']]],
        'core/embed'             => [['caption', 'text', ['figcaption']]],
        'core/accordion-heading' => [['title', 'text', ['span'], 'wp-block-accordion-heading__toggle-title']],
    ];
}

/** True when an open tag carries the class. */
function bulkseme_blk_has_class($doc, array $tok, $class) {
    if ($class === '') {
        return true;
    }
    $list = preg_split('/[ \t\n\r\f]+/', bulkseme_blk_attr_text($doc, $tok, 'class'));
    return in_array($class, is_array($list) ? $list : [], true);
}

/** Add a text node over [$s, $e). */
function bulkseme_blk_add_text(array &$slots, $doc, array $base, $setting, $tag, $s, $e, array $extra = []) {
    $slots[$base['el'] . '|' . $setting] = array_merge($base, [
        'setting' => $setting, 'kind' => 'text', 'tag' => $tag, 's' => $s, 'e' => $e,
        'text' => substr($doc, $s, $e - $s),
    ], $extra);
}

/** Add an alt or link node for an attribute of an open tag. */
function bulkseme_blk_add_attr(array &$slots, $doc, array $base, $setting, $kind, array $tok, $attr) {
    // Only what an edit needs is kept: where the tag name ends and where this one attribute is.
    $slim = ['n' => $tok['n'], 'ne' => $tok['ne'], 'a' => isset($tok['a'][$attr]) ? [$attr => $tok['a'][$attr]] : []];
    $slots[$base['el'] . '|' . $setting] = array_merge($base, [
        'setting' => $setting, 'kind' => $kind, 'tag' => $tok['n'], 'tok' => $slim, 'attr' => $attr,
        'text' => bulkseme_blk_attr_text($doc, $slim, $attr),
    ]);
}

/** Where a tag's name is, which is all a heading level edit needs of it. */
function bulkseme_blk_tag_name_at(array $tok) {
    return ['s' => $tok['s'], 'ne' => $tok['ne'], 'n' => $tok['n']];
}

/** The most nodes one page lists. */
function bulkseme_blk_max_nodes() {
    return 5000;
}

/**
 * Nodes of one known core block, from its own HTML. False when that HTML
 * cannot be read with certainty; null when the page passes the node limit.
 */
function bulkseme_blk_block_slots($doc, array $item, array $base, array &$slots) {
    $map    = bulkseme_blk_block_map();
    $chunks = [];
    foreach ($item['content'] as $k => $range) {
        if ($range === null) {
            continue;
        }
        // The whole of the block's own HTML must read cleanly, whichever node is asked for.
        $pos = $range[0];
        while (($t = bulkseme_blk_next($doc, $pos, $range[1])) !== null) {
            if ($t === false) {
                return false;
            }
        }
        // Followed by an inner block: a list item's own text may end where its nested list begins.
        $chunks[] = [$range[0], $range[1], array_key_exists($k + 1, $item['content']) && $item['content'][$k + 1] === null];
    }
    $heading = null;
    foreach ($map[$item['name']] as $rule) {
        $setting = $rule[0];
        $kind    = $rule[1];
        $tags    = isset($rule[2]) ? array_fill_keys($rule[2], true) : [];
        $class   = isset($rule[3]) ? $rule[3] : '';
        if ($kind === 'tag') {
            if ($heading === null) {
                continue;
            }
            $level = isset($item['attrs']['level']) ? $item['attrs']['level'] : 2;
            if (!is_int($level) || 'h' . $level !== $heading['open']['n']) {
                continue; // the comment and the markup disagree: leave the level alone
            }
            $slots[$base['el'] . '|level'] = array_merge($base, [
                'setting' => 'level', 'kind' => 'tag', 'tag' => $heading['open']['n'], 'text' => $heading['open']['n'],
                'open' => $heading['open'], 'close' => $heading['close'], 'block_open' => $item['open'],
                'attrs_at' => $item['attrs_at'], 'attrs' => $item['attrs'],
            ]);
            continue;
        }
        $index = 0;
        foreach ($chunks as $chunk) {
            list($from, $to, $before_inner) = $chunk;
            $pos = $from;
            while (($t = bulkseme_blk_next($doc, $pos, $to)) !== null) {
                if ($t === false) {
                    return false;
                }
                if ($t['t'] !== 'open' || !isset($tags[$t['n']]) || !bulkseme_blk_has_class($doc, $t, $class)) {
                    continue;
                }
                if ($kind === 'url' || $kind === 'alt') {
                    bulkseme_blk_add_attr($slots, $doc, $base, $setting, $kind, $t, $kind === 'url' ? 'href' : 'alt');
                    continue 3;
                }
                $leaf = $t['self'] ? null : bulkseme_blk_leaf_end($doc, $t, $to, $kind === 'li_head' && $before_inner);
                if ($kind === 'each') {
                    if ($leaf !== null) {
                        bulkseme_blk_add_text($slots, $doc, $base, $setting . ':' . $index, $t['n'], $t['e'], $leaf['end']);
                        $pos = $leaf['close'] !== null ? $leaf['close']['e'] : $to;
                        if (count($slots) > bulkseme_blk_max_nodes()) {
                            return null;
                        }
                    }
                    $index++;
                    continue;
                }
                if ($leaf !== null) {
                    bulkseme_blk_add_text($slots, $doc, $base, $setting, $t['n'], $t['e'], $leaf['end']);
                    if ($setting === 'content' && $item['name'] === 'core/heading' && $leaf['close'] !== null) {
                        $heading = ['open' => bulkseme_blk_tag_name_at($t), 'close' => bulkseme_blk_tag_name_at($leaf['close'])];
                    }
                }
                continue 3; // the first match is the one Gutenberg reads, editable or not
            }
        }
    }
    return true;
}

/**
 * Nodes of classic HTML between two offsets (a classic page, or a classic
 * block among blocks): paragraphs, headings, list items, table cells and the
 * like whose content is text and inline markup, the stretches of bare text a
 * classic page turns into paragraphs, and the alt text of every image. Read
 * in one pass with the cursor, so a large page needs little memory. False
 * when the HTML cannot be read with certainty; null when the page passes the
 * node limit.
 */
function bulkseme_blk_classic_slots($doc, $from, $to, array $base, array &$slots) {
    $leafs = array_fill_keys(['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'dt', 'dd', 'td', 'th', 'figcaption', 'caption', 'summary', 'blockquote', 'pre', 'address'], true);
    $phr   = bulkseme_blk_phrasing();
    $void  = bulkseme_blk_void();
    $max   = bulkseme_blk_max_nodes();
    $texts = [];
    $imgs  = [];
    $wrap  = [];
    $open  = [];
    $run   = null;
    $pos   = $from;
    while (true) {
        $t = bulkseme_blk_next($doc, $pos, $to);
        if ($t === false) {
            return false;
        }
        if (count($slots) + count($texts) + count($imgs) > $max) {
            return null;
        }
        $inline = $t !== null && ($t['t'] === 'text' || (($t['t'] === 'open' || $t['t'] === 'close') && isset($phr[$t['n']])));
        if ($inline) {
            if ($run === null) {
                $run = ['s' => $t['s'], 'e' => $t['e'], 'tag' => $wrap ? end($wrap) : '', 'stack' => [], 'ok' => true, 'cuts' => []];
            }
            bulkseme_blk_run_add($doc, $run, $t, $imgs);
            if (!empty($run['many'])) {
                return null;
            }
            continue;
        }
        if ($run !== null) {
            foreach (bulkseme_blk_run_pieces($doc, $run) as $piece) {
                $texts[] = ['s' => $piece[0], 'e' => $piece[1], 'tag' => $run['tag'], 'bare' => true];
            }
            $run = null;
        }
        if ($t === null) {
            break;
        }
        if ($t['t'] === 'open' && isset($leafs[$t['n']]) && !$t['self']) {
            $inner = [];
            $leaf  = bulkseme_blk_leaf_end($doc, $t, $to, false, $inner);
            if ($leaf !== null) {
                foreach ($inner as $img) {
                    $imgs[] = $img;
                }
                list($s, $e) = bulkseme_blk_trim($doc, $t['e'], $leaf['end']);
                $x           = ['s' => $s, 'e' => $e, 'tag' => $t['n'], 'bare' => false];
                if (preg_match('/^h[1-6]$/', $t['n'])) {
                    $x['open']  = bulkseme_blk_tag_name_at($t);
                    $x['close'] = bulkseme_blk_tag_name_at($leaf['close']);
                }
                $texts[] = $x;
                $pos     = $leaf['close']['e'];
                continue;
            }
        }
        if ($t['t'] === 'open' && !isset($void[$t['n']]) && !$t['self']) {
            $wrap[]         = $t['n'];
            $open[$t['n']] = isset($open[$t['n']]) ? $open[$t['n']] + 1 : 1;
        } elseif ($t['t'] === 'close' && !empty($open[$t['n']])) {
            // Close down to the matching element. Each element is closed once, so the whole pass stays linear.
            do {
                $top = array_pop($wrap);
                $open[$top]--;
            } while ($top !== $t['n']);
        }
    }
    foreach ($texts as $k => $x) {
        bulkseme_blk_add_text($slots, $doc, $base, 'text:' . $k, $x['tag'], $x['s'], $x['e'], ['classic' => true, 'bare' => $x['bare']]);
        if (isset($x['open'])) {
            $slots[$base['el'] . '|level:' . $k] = array_merge($base, [
                'setting' => 'level:' . $k, 'kind' => 'tag', 'tag' => $x['tag'], 'text' => $x['tag'],
                'open' => $x['open'], 'close' => $x['close'], 'block_open' => null, 'attrs_at' => null, 'attrs' => null,
            ]);
        }
    }
    foreach ($imgs as $k => $img) {
        bulkseme_blk_add_attr($slots, $doc, $base, 'alt:' . $k, 'alt', $img, 'alt');
    }
    return count($slots) > $max ? null : true;
}

/** [start, end] without the white space at either end. */
function bulkseme_blk_trim($doc, $s, $e) {
    while ($s < $e && strpos(" \t\n\r\f", $doc[$s]) !== false) {
        $s++;
    }
    while ($e > $s && strpos(" \t\n\r\f", $doc[$e - 1]) !== false) {
        $e--;
    }
    return [$s, $e];
}

/**
 * Add a token to a run of bare text and inline markup in classic HTML: note
 * where a blank line starts a new paragraph, and mark the run unusable when
 * its inline markup is not closed in order, a "<" starts no tag, or a blank
 * line falls inside an inline element. Images are noted either way.
 */
function bulkseme_blk_run_add($doc, array &$run, array $t, array &$imgs) {
    $run['e'] = $t['e'];
    if ($t['t'] === 'text') {
        if (!empty($t['lt'])) {
            $run['ok'] = false;
            return;
        }
        if (!$run['ok']) {
            return;
        }
        // One blank line or a run of them is one cut. Found one at a time and counted, so a page of
        // blank lines costs no more memory than the cuts a page could sensibly have.
        // The search stays inside this text, so no search runs on past it.
        $text = substr($doc, $t['s'], $t['e'] - $t['s']);
        $from = 0;
        while (preg_match('/\n(?:[ \t\r\f]*+\n)++/', $text, $hit, PREG_OFFSET_CAPTURE, $from) === 1) {
            if ($run['stack']) {
                $run['ok'] = false;
                return;
            }
            if (count($run['cuts']) >= 2 * bulkseme_blk_max_nodes()) {
                $run['many'] = true;
                return;
            }
            $run['cuts'][] = [$t['s'] + $hit[0][1], $t['s'] + $hit[0][1] + strlen($hit[0][0])];
            $from          = $hit[0][1] + strlen($hit[0][0]);
        }
        if (preg_last_error() !== PREG_NO_ERROR) {
            $run['ok'] = false; // a search that gave up must not merge two paragraphs into one node
        }
        return;
    }
    if ($t['t'] === 'open') {
        if ($t['n'] === 'img') {
            $imgs[] = $t;
        }
        $void = bulkseme_blk_void();
        if (isset($void[$t['n']])) {
            return;
        }
        if ($t['self']) {
            $run['ok'] = false;
            return;
        }
        $run['stack'][] = $t['n'];
        return;
    }
    if ($run['stack'] && end($run['stack']) === $t['n']) {
        array_pop($run['stack']);
    } else {
        $run['ok'] = false;
    }
}

/** The pieces of a finished run that show text, split at blank lines, as [start, end]. */
function bulkseme_blk_run_pieces($doc, array $run) {
    if (!$run['ok'] || $run['stack']) {
        return [];
    }
    $pieces = [];
    $from   = $run['s'];
    foreach (array_merge($run['cuts'], [[$run['e'], $run['e']]]) as $cut) {
        list($s, $e) = bulkseme_blk_trim($doc, $from, $cut[0]);
        if ($e > $s && bulkseme_blk_has_text(substr($doc, $s, $e - $s))) {
            $pieces[] = [$s, $e];
        }
        $from = $cut[1];
    }
    return $pieces;
}

/**
 * The page's nodes. Returns ['slots' => [el|setting => node with its position],
 * 'skipped' => [block name => count], 'count' => int], or WP_Error when the
 * page cannot be read with certainty (then post_content writes still work).
 */
function bulkseme_blk_model($doc) {
    $doc = (string) $doc;
    if (strlen($doc) > bulkseme_blk_max_bytes()) {
        return new WP_Error('page_too_large', 'this page is larger than ' . bulkseme_blk_max_bytes() . ' bytes, so its text is not offered as nodes; send post_content instead', ['status' => 413]);
    }
    // Reading blocks costs memory per block (WordPress's own parse_blocks() too), so a page with more
    // blocks than can hold sensible nodes is turned away before either reads it.
    if (substr_count($doc, '<!-- wp:') > 6000) {
        return new WP_Error('too_many_nodes', 'this page has more than 6000 blocks, so its text is not offered as nodes; send post_content instead', ['status' => 413]);
    }
    if (!bulkseme_blk_comments_sane($doc)) {
        return new WP_Error('blocks_unreadable', 'a block comment on this page opens its settings and does not close them, so WordPress would have to search the rest of the page for each one; its text is not offered as nodes; send post_content instead', ['status' => 409]);
    }
    $tree = bulkseme_blk_scan($doc);
    if ($tree === null || !bulkseme_blk_matches_core($doc, $tree, parse_blocks($doc)) || !bulkseme_blk_delimiters_are_comments($doc, $tree)) {
        return new WP_Error('blocks_unreadable', 'this page cannot be read with certainty (block markup WordPress repairs when it reads it, such as a block left open or closed twice, or HTML a browser could read differently, such as a script, comment or attribute left open across blocks, or inline SVG with its own styles), so its text is not offered as nodes; send post_content instead', ['status' => 409]);
    }
    $slots   = [];
    $skipped = [];
    $map     = bulkseme_blk_block_map();
    // The walk answers true, 'deep' (blocks nested past 64 levels) or 'many' (past the node limit).
    $walk    = function (array $items, $prefix, $raw_prefix, $depth) use (&$walk, &$slots, &$skipped, $doc, $map) {
        if ($depth > 64) {
            return 'deep';
        }
        $vis = 0;
        foreach ($items as $ri => $item) {
            if ($item['name'] === null && $depth === 0 && trim(substr($doc, $item['content'][0][0], $item['content'][0][1] - $item['content'][0][0])) === '') {
                continue; // the white space WordPress keeps between top-level blocks
            }
            $path = $prefix === '' ? (string) $vis : $prefix . '.' . $vis;
            $raw  = $raw_prefix === '' ? (string) $ri : $raw_prefix . '.' . $ri;
            $vis++;
            $base = ['el' => 'block:' . $path, 'block' => $item['name'] === null ? 'core/freeform' : $item['name'], 'raw' => $raw];
            if ($item['name'] === null || $item['name'] === 'core/freeform') {
                foreach ($item['content'] as $range) {
                    $got = $range === null ? true : bulkseme_blk_classic_slots($doc, $range[0], $range[1], $base, $slots);
                    if ($got === null) {
                        return 'many';
                    }
                    if ($got === false) {
                        $skipped['core/freeform'] = isset($skipped['core/freeform']) ? $skipped['core/freeform'] + 1 : 1;
                        break;
                    }
                }
            } elseif (isset($map[$item['name']])) {
                $got = bulkseme_blk_block_slots($doc, $item, $base, $slots);
                if ($got === null) {
                    return 'many';
                }
                if ($got === false) {
                    $skipped[$item['name']] = isset($skipped[$item['name']]) ? $skipped[$item['name']] + 1 : 1;
                }
            } else {
                $own = '';
                foreach ($item['content'] as $range) {
                    $own .= $range === null ? '' : substr($doc, $range[0], $range[1] - $range[0]);
                }
                if (bulkseme_blk_has_text($own)) {
                    $skipped[$item['name']] = isset($skipped[$item['name']]) ? $skipped[$item['name']] + 1 : 1;
                }
            }
            if (count($slots) > bulkseme_blk_max_nodes()) {
                return 'many';
            }
            if ($item['inner']) {
                $got = $walk($item['inner'], $path, $raw, $depth + 1);
                if ($got !== true) {
                    return $got;
                }
            }
        }
        return true;
    };
    $got = $walk($tree, '', '', 0);
    if ($got === 'deep') {
        return new WP_Error('blocks_unreadable', 'blocks are nested too deeply on this page to be offered as nodes; send post_content instead', ['status' => 409]);
    }
    if ($got === 'many') {
        return new WP_Error('too_many_nodes', 'this page has more than ' . bulkseme_blk_max_nodes() . ' text nodes, so they are not listed; send post_content instead', ['status' => 413]);
    }
    return ['slots' => $slots, 'skipped' => $skipped];
}

/** The nodes as GET /content lists them. */
function bulkseme_blk_public_nodes(array $model) {
    $out = [];
    foreach ($model['slots'] as $slot) {
        $node = [
            'el' => $slot['el'], 'setting' => $slot['setting'], 'block' => $slot['block'], 'tag' => $slot['tag'],
            'type' => $slot['kind'] === 'text' ? 'html' : $slot['kind'], 'text' => $slot['text'],
            'html' => $slot['kind'] === 'text', 'editable' => true,
        ];
        if ($slot['kind'] !== 'text') {
            $node['kind'] = $slot['kind'];
        }
        if ($slot['kind'] === 'tag') {
            $node['options'] = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
        }
        if (!empty($slot['bare'])) {
            $node['bare'] = true; // text with no element of its own; a classic page shows it as a paragraph
        }
        $out[] = $node;
    }
    return $out;
}

// ---- Changing nodes ----------------------------------------------------------

/**
 * wp_kses_post() for a node's new value, except that an inline opening tag
 * already in the node, sent back byte for byte, is kept as it is (each one as
 * many times as the node holds it). The block editor writes markup the content
 * filter does not keep, such as a highlight's style="background-color:rgba(..)";
 * cleaning it away would change the page beyond the edit. Nothing new gets
 * through: a kept tag is one the page already holds in that very node, and the
 * whole page still goes through WordPress's own save filters for the account
 * before anything is written (bulkseme_blk_commit()). Null when the masking
 * does not survive the filter intact.
 */
function bulkseme_blk_kses_keeping($value, $old) {
    $old_toks = $old === '' ? [] : bulkseme_blk_tokens($old, 0, strlen($old));
    $new_toks = bulkseme_blk_tokens($value, 0, strlen($value));
    if (!$old_toks || !$new_toks) {
        return wp_kses_post($value);
    }
    $phr  = bulkseme_blk_phrasing();
    $have = [];
    foreach ($old_toks as $t) {
        if ($t['t'] === 'open' && isset($phr[$t['n']])) {
            $bytes        = substr($old, $t['s'], $t['e'] - $t['s']);
            $have[$bytes] = isset($have[$bytes]) ? $have[$bytes] + 1 : 1;
        }
    }
    if (!$have) {
        return wp_kses_post($value);
    }
    $mark   = 'bsmk' . strtolower(wp_generate_password(16, false)) . 'q';
    $kept   = [];
    $masked = '';
    foreach ($new_toks as $t) {
        $bytes = substr($value, $t['s'], $t['e'] - $t['s']);
        if ($t['t'] === 'open' && !empty($have[$bytes])) {
            $have[$bytes]--;
            $key          = $mark . count($kept) . 'z';
            $kept[$key]   = $bytes;
            $masked      .= $key;
            continue;
        }
        $masked .= $bytes;
    }
    $clean = wp_kses_post($masked);
    foreach ($kept as $key => $bytes) {
        if (substr_count($clean, $key) !== 1) {
            return null;
        }
        $clean = str_replace($key, $bytes, $clean);
    }
    return $clean;
}

/**
 * A new value for a text node: inline markup only, closed in order, and
 * cleaned with the post content allowlist unless raw HTML is allowed for this
 * request. Returns [clean value, whether cleaning changed it] or WP_Error.
 */
function bulkseme_blk_clean_text($value, $raw_ok, array $slot) {
    if (!is_string($value) && !is_int($value) && !is_float($value)) {
        return new WP_Error('invalid_value', 'value must be text');
    }
    $sent = bulkseme_content_utf8((string) $value);
    if (strlen($sent) > 65536) {
        return new WP_Error('invalid_value', 'value is longer than 65536 bytes');
    }
    $clean = $raw_ok ? $sent : bulkseme_blk_kses_keeping($sent, isset($slot['text']) ? (string) $slot['text'] : '');
    if ($clean === null) {
        return new WP_Error('invalid_value', 'value could not be cleaned');
    }
    if (!empty($slot['classic'])) {
        $clean = trim($clean, " \t\n\r\f");
    }
    if (strpos($clean, '<!--') !== false) {
        return new WP_Error('invalid_value', 'HTML comments are not allowed in node text: on a block page they can open or close a block');
    }
    $toks = bulkseme_blk_tokens($clean, 0, strlen($clean));
    if ($toks === null) {
        return new WP_Error('invalid_value', 'value is not well-formed HTML (an unclosed tag or quote)');
    }
    $phr   = bulkseme_blk_phrasing();
    $void  = bulkseme_blk_void();
    $link  = in_array($slot['tag'], ['a', 'button'], true);
    $stack = [];
    foreach ($toks as $t) {
        if ($t['t'] === 'text') {
            if (!empty($t['lt'])) {
                return new WP_Error('invalid_value', 'send a "<" in text as &lt;');
            }
            continue;
        }
        if ($t['t'] !== 'open' && $t['t'] !== 'close') {
            return new WP_Error('invalid_value', 'value holds markup that is not inline text');
        }
        if (!isset($phr[$t['n']])) {
            return new WP_Error('invalid_value', 'only inline markup (strong, em, a, br, span, code and the like) may be used in one node; <' . $t['n'] . '> would change the page structure. Send post_content to restructure the page');
        }
        if ($link && $t['n'] === 'a') {
            return new WP_Error('invalid_value', 'a link or button text cannot hold another link');
        }
        if ($t['t'] === 'open') {
            if (isset($void[$t['n']])) {
                continue;
            }
            if ($t['self']) {
                return new WP_Error('invalid_value', '<' . $t['n'] . '/> is not a self-closing element; close it with </' . $t['n'] . '>');
            }
            $stack[] = $t['n'];
        } elseif ($stack && end($stack) === $t['n']) {
            array_pop($stack);
        } else {
            return new WP_Error('invalid_value', '</' . $t['n'] . '> closes nothing that is open in the value');
        }
    }
    if ($stack) {
        return new WP_Error('invalid_value', '<' . end($stack) . '> is not closed in the value');
    }
    if (!empty($slot['classic']) && preg_match('/\n[ \t\r\f]*\n/', $clean)) {
        return new WP_Error('invalid_value', 'a blank line would start a new paragraph on a classic page; send one paragraph per node');
    }
    if (!empty($slot['bare']) && !bulkseme_blk_has_text($clean)) {
        return new WP_Error('invalid_value', 'this text has no element of its own, so it cannot be emptied as a node; send post_content to remove it');
    }
    return [$clean, $clean !== $sent];
}

/** Plain text for an alt attribute, or WP_Error. */
function bulkseme_blk_clean_plain($value) {
    if (!is_string($value) && !is_int($value) && !is_float($value)) {
        return new WP_Error('invalid_value', 'value must be text');
    }
    // Size first: wp_strip_all_tags() costs time that grows with the square of some inputs.
    $value = (string) $value;
    if (strlen($value) > 8192) {
        return new WP_Error('invalid_value', 'alt text is longer than 8192 bytes');
    }
    $text = wp_strip_all_tags(bulkseme_content_utf8($value));
    $text = preg_replace('/[\s\x{00A0}]+/u', ' ', $text);
    $text = trim(is_string($text) ? $text : '');
    if (strlen($text) > 2000) {
        return new WP_Error('invalid_value', 'alt text is longer than 2000 bytes');
    }
    return $text;
}

/** Edits that set an attribute of an open tag to a text value (encoded for an attribute). */
function bulkseme_blk_attr_edits(array $tok, $attr, $text) {
    $enc = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
    if (!isset($tok['a'][$attr])) {
        return [[$tok['ne'], $tok['ne'], ' ' . $attr . '="' . $enc . '"']];
    }
    $a = $tok['a'][$attr];
    if ($a['v'] === null) {
        return [[$a['ne'], $a['ne'], '="' . $enc . '"']];
    }
    if ($a['v'][2] === '') {
        return [[$a['v'][0], $a['v'][1], '"' . $enc . '"']];
    }
    return [[$a['v'][0], $a['v'][1], $enc]];
}

/**
 * The byte edits for one update, or WP_Error. Returns ['edits' => [[start, end,
 * text]], 'after' => the node's new text, 'sanitized' => bool] or the string
 * 'unchanged'. With $strict, a text value the content filter would change is
 * refused instead of cleaned (find and replace must change only what it found).
 */
function bulkseme_blk_edits_for($doc, array $slot, $value, $raw_ok, $strict = false) {
    if ($slot['kind'] === 'text') {
        $clean = bulkseme_blk_clean_text($value, $raw_ok, $slot);
        if (is_wp_error($clean)) {
            return $clean;
        }
        if ($strict && $clean[1]) {
            return new WP_Error('would_change_markup', 'the content filter would also change markup in this text that the replacement did not touch, so it was left alone');
        }
        if ($clean[0] === $slot['text']) {
            return 'unchanged';
        }
        return ['edits' => [[$slot['s'], $slot['e'], $clean[0]]], 'after' => $clean[0], 'sanitized' => $clean[1]];
    }
    if ($slot['kind'] === 'alt') {
        $text = bulkseme_blk_clean_plain($value);
        if (is_wp_error($text)) {
            return $text;
        }
        if ($text === $slot['text'] && isset($slot['tok']['a']['alt'])) {
            return 'unchanged';
        }
        return ['edits' => bulkseme_blk_attr_edits($slot['tok'], 'alt', $text), 'after' => $text, 'sanitized' => false];
    }
    if ($slot['kind'] === 'url') {
        $url = bulkseme_bb_sanitize_url($value);
        if ($url === null || $url === '') {
            return new WP_Error('invalid_value', 'not a usable link: send an http(s) address, a path, an #anchor, mailto: or tel:');
        }
        if ($url === $slot['text']) {
            return 'unchanged';
        }
        return ['edits' => bulkseme_blk_attr_edits($slot['tok'], 'href', $url), 'after' => $url, 'sanitized' => $url !== (string) $value];
    }
    // A heading level.
    $want = is_string($value) ? strtolower(trim($value)) : (is_int($value) ? 'h' . $value : '');
    if (preg_match('/^[1-6]$/', $want)) {
        $want = 'h' . $want;
    }
    if (!preg_match('/^h[1-6]$/', $want)) {
        return new WP_Error('invalid_value', 'a heading level is h1 to h6');
    }
    if ($want === $slot['text']) {
        return 'unchanged';
    }
    $open  = $slot['open'];
    $close = $slot['close'];
    $edits = [
        [$open['s'] + 1, $open['ne'], $want],
        [$close['s'] + 2, $close['ne'], $want],
    ];
    if ($slot['block_open'] !== null) {
        // The block comment keeps the level as well (left out when it is the default, 2).
        $attrs = is_array($slot['attrs']) ? $slot['attrs'] : [];
        $level = (int) substr($want, 1);
        if ($level === 2) {
            unset($attrs['level']);
        } else {
            $attrs['level'] = $level;
        }
        $json = $attrs ? serialize_block_attributes($attrs) : '';
        if ($slot['attrs_at'] !== null) {
            $at      = $slot['attrs_at'];
            $old     = substr($doc, $at[0], $at[1]);
            $trail   = substr($old, strlen(rtrim($old)));
            $edits[] = [$at[0], $at[0] + $at[1], $json === '' ? '' : $json . $trail];
        } elseif ($json !== '') {
            $end     = $slot['block_open'][0] + $slot['block_open'][1] - 3; // just before "-->"
            $edits[] = [$end, $end, $json . ' '];
        }
    }
    return ['edits' => $edits, 'after' => $want, 'sanitized' => false];
}

/** True when two byte edits touch the same bytes (an insertion counts inside a range it falls in). */
function bulkseme_blk_overlap(array $a, array $b) {
    if ($a[0] === $a[1] || $b[0] === $b[1]) {
        $p = $a[0] === $a[1] ? $a : $b;
        $r = $a[0] === $a[1] ? $b : $a;
        return $r[0] === $r[1] ? $p[0] === $r[0] : ($p[0] > $r[0] && $p[0] < $r[1]);
    }
    return max($a[0], $b[0]) < min($a[1], $b[1]);
}

/**
 * Apply updates[] to the page. Returns [results, new content, changed count,
 * expectations for bulkseme_blk_verify()].
 */
function bulkseme_blk_apply($doc, array $model, array $updates, $raw_ok, $strict = false) {
    $results = [];
    $edits   = [];
    $changed = 0;
    $seen    = [];
    $expect  = ['values' => [], 'touched' => [], 'level' => []];
    foreach ($updates as $u) {
        $el      = is_array($u) && isset($u['el']) && is_string($u['el']) ? $u['el'] : '';
        $setting = is_array($u) && isset($u['setting']) && is_string($u['setting']) ? $u['setting'] : '';
        $res     = ['el' => $el, 'setting' => $setting];
        if ($el === '' || $setting === '' || !array_key_exists('value', $u)) {
            $res['status'] = 'invalid_item';
            $res['error']  = 'each update needs el, setting and value';
            $results[]     = $res;
            continue;
        }
        $key = $el . '|' . $setting;
        if (isset($seen[$key])) {
            $res['status'] = 'duplicate';
            $results[]     = $res;
            continue;
        }
        $seen[$key] = true;
        if (!isset($model['slots'][$key])) {
            $res['status'] = 'not_found';
            $results[]     = $res;
            continue;
        }
        $slot = $model['slots'][$key];
        $made = bulkseme_blk_edits_for($doc, $slot, $u['value'], $raw_ok, $strict);
        if (is_wp_error($made)) {
            $res['status'] = $made->get_error_code();
            $res['error']  = $made->get_error_message();
            $results[]     = $res;
            continue;
        }
        if ($made === 'unchanged') {
            $res['status'] = 'unchanged';
            $results[]     = $res;
            continue;
        }
        foreach ($made['edits'] as $new) {
            foreach ($edits as $old) {
                if (bulkseme_blk_overlap($new, $old)) {
                    $res['status'] = 'overlaps_other_update';
                    $res['error']  = 'this node lies inside, or around, another node changed in the same request; send it in a request of its own';
                    $results[]     = $res;
                    continue 3;
                }
            }
        }
        foreach ($made['edits'] as $new) {
            $edits[] = $new;
        }
        $expect['values'][$key]         = $made['after'];
        $expect['touched'][$slot['raw']] = true;
        if ($slot['kind'] === 'tag' && $slot['block_open'] !== null) {
            $expect['level'][$slot['raw']] = true;
        }
        $res['status'] = 'ok';
        $res['before'] = $slot['text'];
        $res['after']  = $made['after'];
        if ($made['sanitized']) {
            $res['sanitized'] = true;
        }
        $results[] = $res;
        $changed++;
    }
    usort($edits, function ($a, $b) {
        return $b[0] - $a[0];
    });
    $new = $doc;
    foreach ($edits as $e) {
        $new = substr($new, 0, $e[0]) . $e[2] . substr($new, $e[1]);
    }
    $expect['edits'] = $edits;
    return [$results, $new, $changed, $expect];
}

/**
 * What a text node should read after the edits: its old text with every edit
 * that falls inside it applied (an image's alt changed inside a paragraph
 * changes that paragraph's HTML too). Null when an edit crosses its edge,
 * which no update should ever make.
 */
function bulkseme_blk_expected_text(array $slot, array $edits) {
    $text = $slot['text'];
    foreach ($edits as $e) {
        // $edits run from the end of the page to its start, so earlier offsets stay valid.
        // The node's own replacement counts (also on an empty node); otherwise an edit counts when it
        // overlaps the node, and an insertion only strictly inside it.
        $whole = $e[0] === $slot['s'] && $e[1] === $slot['e'];
        if (!$whole && ($e[1] <= $slot['s'] || $e[0] >= $slot['e'])) {
            continue;
        }
        if ($e[0] < $slot['s'] || $e[1] > $slot['e']) {
            return null;
        }
        $text = substr($text, 0, $e[0] - $slot['s']) . $e[2] . substr($text, $e[1] - $slot['s']);
    }
    return $text;
}

/**
 * Same blocks in the same order with the same attributes and the same HTML,
 * except the HTML of blocks an update touched and the level of headings whose
 * level changed.
 */
function bulkseme_blk_same_tree($a, $b, array $touched, array $level, $prefix = '', $depth = 0) {
    if ($depth > 64 || !is_array($a) || !is_array($b) || count($a) !== count($b)) {
        return false;
    }
    $b = array_values($b);
    foreach (array_values($a) as $i => $x) {
        $y = isset($b[$i]) && is_array($b[$i]) ? $b[$i] : null;
        $p = $prefix === '' ? (string) $i : $prefix . '.' . $i;
        if ($y === null || $x['blockName'] !== $y['blockName']) {
            return false;
        }
        $xa = $x['attrs'];
        $ya = $y['attrs'];
        if (isset($level[$p]) && is_array($xa) && is_array($ya)) {
            unset($xa['level'], $ya['level']);
        }
        if ($xa !== $ya || count($x['innerContent']) !== count($y['innerContent'])) {
            return false;
        }
        $yc = array_values($y['innerContent']);
        foreach (array_values($x['innerContent']) as $k => $c) {
            if (($c === null) !== ($yc[$k] === null)) {
                return false;
            }
            if ($c !== null && !isset($touched[$p]) && $c !== $yc[$k]) {
                return false;
            }
        }
        if (!bulkseme_blk_same_tree($x['innerBlocks'], $y['innerBlocks'], $touched, $level, $p, $depth + 1)) {
            return false;
        }
    }
    return true;
}

/**
 * Does the new content hold exactly what the updates meant? The same blocks
 * (bulkseme_blk_same_tree), every text, link and level node where it was with
 * its old value, or with the new one where an update set it, and no node more
 * or less. Image alt texts are compared one by one when the number of images
 * did not change (a new text value may add or drop an inline image).
 */
function bulkseme_blk_verify($old_doc, $new_doc, array $old_model, array $expect) {
    $new_model = bulkseme_blk_model($new_doc);
    if (is_wp_error($new_model)) {
        return false;
    }
    if (!bulkseme_blk_same_tree(parse_blocks($old_doc), parse_blocks($new_doc), $expect['touched'], $expect['level'])) {
        return false;
    }
    $count = function (array $slots, $alt) {
        $n = 0;
        foreach ($slots as $s) {
            if (($s['kind'] === 'alt') === $alt) {
                $n++;
            }
        }
        return $n;
    };
    if ($count($old_model['slots'], false) !== $count($new_model['slots'], false)) {
        return false;
    }
    $alts_same = $count($old_model['slots'], true) === $count($new_model['slots'], true);
    if (!$alts_same && !bulkseme_blk_verify_moved_alts($old_doc, $new_doc, $old_model, $new_model, $expect)) {
        return false;
    }
    foreach ($old_model['slots'] as $key => $slot) {
        if ($slot['kind'] === 'alt' && !$alts_same) {
            continue; // numbered by position, so checked by bulkseme_blk_verify_moved_alts() instead
        }
        if ($slot['kind'] === 'text') {
            $want = bulkseme_blk_expected_text($slot, $expect['edits']);
            if ($want === null || (array_key_exists($key, $expect['values']) && $expect['values'][$key] !== $want)) {
                return false;
            }
        } else {
            $want = array_key_exists($key, $expect['values']) ? $expect['values'][$key] : $slot['text'];
        }
        if (!isset($new_model['slots'][$key]) || $new_model['slots'][$key]['text'] !== $want) {
            return false;
        }
    }
    return true;
}

/**
 * When an edit put images into a text node or took them out, image alt nodes
 * are numbered anew, so they cannot be compared by name. Instead every image
 * outside the edited text must still be an image, where the edits moved it,
 * with the alt text it had or the one an update gave it; and every image now
 * on the page must be one of those, or lie inside a value an update wrote.
 */
function bulkseme_blk_verify_moved_alts($old_doc, $new_doc, array $old_model, array $new_model, array $expect) {
    $edits = $expect['edits'];
    usort($edits, function ($a, $b) {
        return $a[0] - $b[0];
    });
    $ranges = [];
    $shift  = 0;
    foreach ($edits as $e) {
        $ranges[] = [$e[0] + $shift, $e[0] + $shift + strlen($e[2])];
        $shift   += strlen($e[2]) - ($e[1] - $e[0]);
    }
    $kept = [];
    foreach ($old_model['slots'] as $key => $slot) {
        if ($slot['kind'] !== 'alt') {
            continue;
        }
        $at    = $slot['tok']['ne'] - strlen($slot['tok']['n']) - 1;
        $moved = 0;
        foreach ($edits as $e) {
            if ($e[0] <= $at && $e[1] > $at) {
                continue 2; // inside a text node an update replaced: that image is part of the new value
            }
            if ($e[1] <= $at && !($e[0] === $e[1] && $e[0] === $at)) {
                $moved += strlen($e[2]) - ($e[1] - $e[0]);
            }
        }
        $tok = bulkseme_blk_tag_at($new_doc, $at + $moved, strlen($new_doc));
        if (!is_array($tok) || $tok['t'] !== 'open' || $tok['n'] !== 'img') {
            return false;
        }
        $want = array_key_exists($key, $expect['values']) ? $expect['values'][$key] : $slot['text'];
        if (bulkseme_blk_attr_text($new_doc, $tok, 'alt') !== $want) {
            return false;
        }
        $kept[$at + $moved] = true;
    }
    foreach ($new_model['slots'] as $slot) {
        if ($slot['kind'] !== 'alt') {
            continue;
        }
        $at = $slot['tok']['ne'] - strlen($slot['tok']['n']) - 1;
        if (isset($kept[$at])) {
            continue;
        }
        foreach ($ranges as $r) {
            if ($r[0] <= $at && $at < $r[1]) {
                continue 2;
            }
        }
        return false;
    }
    return true;
}

/**
 * Text or an attribute value as a browser reads it. WordPress 6.6 and later
 * have the HTML decoder that follows the browser's rules, including a
 * character reference written without its ";" ("&copy 2024"). On older
 * WordPress, html_entity_decode() would leave such a reference as it is while
 * a browser reads it, so text that holds one is compared as written: any
 * rewrite of it then counts as a change.
 */
function bulkseme_blk_decode($text, $attribute) {
    if (class_exists('WP_HTML_Decoder')) {
        return $attribute ? WP_HTML_Decoder::decode_attribute($text) : WP_HTML_Decoder::decode_text_node($text);
    }
    if (preg_match('/&#?[a-zA-Z0-9]+(?![a-zA-Z0-9;])/', $text)) {
        return "\0as-written:" . $text;
    }
    return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * What one token means to a browser and to the block editor: an element by
 * name with its attribute values (entities decoded, in name order) and, for a
 * raw-text element, its raw content; a closing tag by name; a block comment by
 * name and attributes; any other comment as it is.
 */
function bulkseme_blk_meaning_of($html, array $t) {
    if ($t['t'] === 'open') {
        $attrs = [];
        foreach ($t['a'] as $name => $a) {
            $attrs[$name] = $a['v'] === null ? '' : bulkseme_blk_decode(substr($html, $a['v'][0], $a['v'][1] - $a['v'][0]), true);
        }
        ksort($attrs);
        $raw = isset($t['raw_end']) ? ':' . substr($html, $t['e'], $t['raw_end'] - $t['e']) : '';
        return 'o:' . $t['n'] . ':' . wp_json_encode($attrs) . $raw;
    }
    if ($t['t'] === 'close') {
        return 'c:' . $t['n'];
    }
    $bytes = substr($html, $t['s'], $t['e'] - $t['s']);
    if (preg_match('/^<!--\s+(\/)?wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+({.*}\s+)?(\/)?-->$/s', $bytes, $m)) {
        $attrs = isset($m[4]) && $m[4] !== '' ? json_decode($m[4], true) : [];
        return 'b:' . $m[1] . ':' . ($m[2] !== '' ? $m[2] : 'core/') . $m[3] . ':' . (isset($m[5]) ? $m[5] : '') . ':' . wp_json_encode($attrs);
    }
    return 'm:' . $bytes;
}

/**
 * The next item of what a page means (bulkseme_blk_meaning_of(), with text
 * between tags joined and its entities decoded), from a reading state
 * ['pos' => offset, 'to' => end, 'pending' => token or null]. Null at the end,
 * false when the page cannot be read with certainty.
 */
function bulkseme_blk_meaning_next($html, array &$st) {
    $text = [];
    while (true) {
        if ($st['pending'] !== null) {
            $t             = $st['pending'];
            $st['pending'] = null;
        } else {
            $t = bulkseme_blk_next($html, $st['pos'], $st['to']);
        }
        if ($t === false) {
            return false;
        }
        if ($t !== null && $t['t'] === 'text') {
            $text[] = substr($html, $t['s'], $t['e'] - $t['s']); // joined once below, not copied again per piece
            continue;
        }
        if ($text) {
            $st['pending'] = $t;
            return 't:' . bulkseme_blk_decode(implode('', $text), false);
        }
        return $t === null ? null : bulkseme_blk_meaning_of($html, $t);
    }
}

/**
 * True when two versions of a page mean the same to a browser and to the
 * block editor: the same elements in the same order with the same attribute
 * values, the same text once entities are decoded, and the same block
 * comments by name and attributes. WordPress's content filter tidies a page
 * this way for an account without unfiltered_html on every save, in the
 * editor too (a space before "/>", entities written another way, block
 * attributes encoded again); that is no change to the page. Anything it
 * removes or alters is. Both pages are read side by side, item by item.
 */
function bulkseme_blk_same_meaning($a, $b) {
    $sa = ['pos' => 0, 'to' => strlen($a), 'pending' => null];
    $sb = ['pos' => 0, 'to' => strlen($b), 'pending' => null];
    while (true) {
        $x = bulkseme_blk_meaning_next($a, $sa);
        $y = bulkseme_blk_meaning_next($b, $sb);
        if ($x === false || $y === false || $x !== $y) {
            return false;
        }
        if ($x === null) {
            return true;
        }
    }
}

/** Display name of another user who has this post open in the editor right now, or null. */
function bulkseme_blk_locked_by($post_id) {
    $lock = get_post_meta($post_id, '_edit_lock', true);
    if (!is_string($lock) || $lock === '') {
        return null;
    }
    $parts = explode(':', $lock);
    $time  = (int) $parts[0];
    $user  = isset($parts[1]) ? (int) $parts[1] : (int) get_post_meta($post_id, '_edit_last', true);
    // The editor renews its lock every minute or so; WordPress treats one older than 150 seconds as gone.
    if ($time <= time() - 150 || $user <= 0 || $user === get_current_user_id()) {
        return null;
    }
    // A lock held by an account that no longer exists holds nothing.
    $who = get_userdata($user);
    return $who ? (string) $who->display_name : null;
}

/** True when updates[] names block or classic nodes (el "block:<path>"). */
function bulkseme_blk_names_nodes($updates) {
    foreach (is_array($updates) ? $updates : [] as $u) {
        if (is_array($u) && isset($u['el']) && is_string($u['el']) && strncmp($u['el'], 'block:', 6) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Store new post content made by node updates: after the checks, a backup,
 * then the write, then a read-back. Nothing is written when the result is not
 * exactly what the updates meant, or when WordPress's save filters for this
 * account would change other parts of the page.
 */
function bulkseme_blk_commit($post, array $det, $doc, $new, array $model, array $results, $changed, array $expect, $dry_run) {
    $id  = (int) $post->ID;
    $out = [
        'id'      => $id,
        'builder' => $det['builder'],
        'dry_run' => (bool) $dry_run,
        'count'   => count($results),
        'changed' => $changed,
        'results' => $results,
    ];
    if ($changed === 0 || $new === $doc) {
        $out['changed']   = 0;
        $out['data_hash'] = md5($doc);
        return $out;
    }
    if (!bulkseme_blk_verify($doc, $new, $model, $expect)) {
        return new WP_Error('verify_failed', 'the edited page did not read back as exactly the change asked for, so nothing was written; send post_content for this change', ['status' => 409, 'results' => $results]);
    }
    // WordPress's save filters (the content filter for an account without unfiltered_html, and others)
    // run over the whole page. Tidying that keeps its meaning is what every save in the editor does
    // for this account too; anything they would remove or alter would change the page beyond the edit.
    $final = wp_unslash(sanitize_post_field('post_content', wp_slash($new), $id, 'db'));
    if ($final !== $new && !bulkseme_blk_same_meaning($new, $final)) {
        return new WP_Error('save_would_change_page', 'saving would also change other parts of this page (WordPress filters the whole page for this account and would remove or alter markup only an account allowed unfiltered HTML may keep), so nothing was written', ['status' => 409, 'results' => $results]);
    }
    $out['bytes_before'] = strlen($doc);
    $out['bytes_after']  = strlen($final);
    if ($final !== $new) {
        $out['tidied_on_save'] = true;
    }
    if ($dry_run) {
        $out['data_hash'] = md5($doc);
        return $out;
    }
    // The older backups are trimmed only once the write has gone through: a write refused at save time
    // takes its own backup away again and leaves the ten kept before it as they were.
    $backup_ts = bulkseme_backup_add('post:' . $id, $id, 'post_content', $doc, 'pre-update', [], false);
    if (!$backup_ts) {
        return new WP_Error('backup_failed', 'could not store a backup of the current content; nothing was written', ['status' => 500]);
    }
    // Other plugins may rewrite the content while it is saved (wp_insert_post_data, or
    // wp_insert_attachment_data for an attachment; SiteOrigin's layout block re-encodes itself on every
    // save). This one-save guard runs last: if what would be stored no longer means what the edit made,
    // the stored content and modified date are kept exactly as they were and the write is refused.
    $blog    = get_current_blog_id();
    $fired   = false;
    $refused = false;
    $was     = get_post($id);
    $guard   = function ($data, $postarr) use ($id, $doc, $new, $final, $blog, $was, &$fired, &$refused) {
        if ($fired || get_current_blog_id() !== $blog || !is_array($data) || !isset($data['post_content']) || !is_array($postarr) || !isset($postarr['ID']) || (int) $postarr['ID'] !== $id) {
            return $data;
        }
        $fired = true;
        if ($was instanceof WP_Post) {
            // Only the content is being edited. The title, excerpt and filtered content go back exactly as
            // stored, so the save filters for this account (kses) do not rewrite them on the way.
            $data['post_title']            = wp_slash($was->post_title);
            $data['post_excerpt']          = wp_slash($was->post_excerpt);
            $data['post_content_filtered'] = wp_slash($was->post_content_filtered);
        }
        $got = wp_unslash($data['post_content']);
        if ($got !== $new && $got !== $final && !bulkseme_blk_same_meaning($new, $got)) {
            $refused              = true;
            $data['post_content'] = wp_slash($doc);
            if ($was instanceof WP_Post) {
                $data['post_modified']     = $was->post_modified;
                $data['post_modified_gmt'] = $was->post_modified_gmt;
            }
        }
        return $data;
    };
    // A refused save stores the old content again; it makes no revision (which would also push the oldest out).
    $no_rev = function ($num, $post) use ($id, &$refused) {
        return ($refused && $post instanceof WP_Post && (int) $post->ID === $id) ? 0 : $num;
    };
    $revisions = wp_get_post_revisions($id, ['fields' => 'ids']);
    add_filter('wp_insert_post_data', $guard, PHP_INT_MAX, 2);
    add_filter('wp_insert_attachment_data', $guard, PHP_INT_MAX, 2);
    add_filter('wp_revisions_to_keep', $no_rev, PHP_INT_MAX, 2);
    try {
        // page_template '': otherwise WordPress checks the stored template again and, when the theme no
        // longer offers it (a page left by Elementor or an earlier theme), answers "Invalid page template"
        // after the content is already saved. The template itself is left as it is.
        $res = wp_update_post(['ID' => $id, 'post_content' => wp_slash($new), 'page_template' => ''], true);
    } finally {
        remove_filter('wp_insert_post_data', $guard, PHP_INT_MAX);
        remove_filter('wp_insert_attachment_data', $guard, PHP_INT_MAX);
        remove_filter('wp_revisions_to_keep', $no_rev, PHP_INT_MAX);
    }
    clean_post_cache($id);
    $stored = (string) get_post_field('post_content', $id, 'raw');
    if ($refused) {
        // The save went ahead with the old content; the revision it made of that is taken away again.
        foreach (array_diff(wp_get_post_revisions($id, ['fields' => 'ids']), $revisions) as $rev) {
            wp_delete_post_revision($rev);
        }
        bulkseme_backup_drop('post:' . $id, $backup_ts);
        return new WP_Error('save_would_change_page', 'another plugin rewrites this page\'s content on every save and would also have changed other parts of it, so the page was left as it was', ['status' => 409, 'results' => $results]);
    }
    bulkseme_backup_trim('post:' . $id);
    if (is_wp_error($res)) {
        return new WP_Error('update_failed', $res->get_error_message(), ['status' => 500, 'backup_ts' => $backup_ts, 'content_changed' => $stored !== $doc]);
    }
    $out['backup_ts'] = $backup_ts;
    $out['data_hash'] = md5($stored);
    if ($stored !== $new) {
        $out['stored_differs'] = true;
        if ($stored === $final) {
            $out['note'] = 'WordPress tidied the markup for this account on save (for example a space before "/>", or entities), as it does on every save in the editor; the page means the same';
        } elseif (bulkseme_blk_same_meaning($new, $stored)) {
            $out['note'] = 'another plugin tidied the content while it was saved, keeping its meaning; GET /content shows the stored page';
        } else {
            // Changed after the guard had run (a plugin saving the post again from a later hook).
            $out['meaning_changed'] = true;
            $out['note']            = 'another plugin changed this page after it was saved, beyond the edit and beyond tidying; check the page. /content/revert with backup_ts puts back the content from before this request';
        }
    }
    do_action('bulkseme_content_updated', $id, $results, get_current_user_id());
    return $out;
}

/** POST /content with updates[] naming nodes on a block or classic page. */
function bulkseme_blk_rest_update($post, array $det, WP_REST_Request $req) {
    $updates = $req->get_param('updates');
    if (!is_array($updates) || !$updates) {
        return new WP_Error('invalid_payload', 'updates[] must be a non-empty array', ['status' => 400]);
    }
    if (count($updates) > 100) {
        return new WP_Error('too_many', 'max 100 updates per request', ['status' => 400]);
    }
    foreach ($updates as $u) {
        if (!is_array($u) || !isset($u['el']) || !is_string($u['el']) || strncmp($u['el'], 'block:', 6) !== 0) {
            return new WP_Error('invalid_payload', 'every update in this request must name a block or classic node (el "block:..."); send Advanced Custom Fields nodes in a request of their own', ['status' => 400]);
        }
    }
    $doc       = (string) $post->post_content;
    $base_hash = $req->get_param('base_hash');
    if ($base_hash !== null && !is_string($base_hash)) {
        return new WP_Error('invalid_payload', 'base_hash must be the data_hash string from GET /content', ['status' => 400]);
    }
    if (is_string($base_hash) && $base_hash !== '' && !hash_equals(md5($doc), $base_hash)) {
        return new WP_Error('hash_conflict', 'page content changed since it was read; re-GET /content and retry', ['status' => 409]);
    }
    $locked = bulkseme_blk_locked_by($post->ID);
    if ($locked !== null && !$req->get_param('force')) {
        return new WP_Error('locked', '"' . $locked . '" has this page open in the editor, and saving there would undo this change; pass force=1 to write anyway', ['status' => 423]);
    }
    $model = bulkseme_blk_model($doc);
    if (is_wp_error($model)) {
        return $model;
    }
    list($results, $new, $changed, $expect) = bulkseme_blk_apply($doc, $model, $updates, bulkseme_content_raw_html_allowed((bool) $req->get_param('unsafe_html')));
    if ($req->get_param('atomic')) {
        foreach ($results as $r) {
            if (!in_array($r['status'], ['ok', 'unchanged'], true)) {
                return new WP_Error('atomic_failed', 'atomic=1 and at least one item failed; nothing was written', ['status' => 409, 'results' => $results]);
            }
        }
    }
    return bulkseme_blk_commit($post, $det, $doc, $new, $model, $results, $changed, $expect, (bool) $req->get_param('dry_run'));
}

/**
 * Find and replace in the visible text of one node's HTML: text between tags
 * only, never inside a tag or an attribute. $find and $replace are plain text
 * and are matched and written HTML-encoded (& as &amp;).
 */
function bulkseme_blk_replace_in_text($html, $find, $replace, $case, &$count, &$budget = null) {
    $count = 0;
    $out   = '';
    $pos   = 0;
    $to    = strlen($html);
    while (($t = bulkseme_blk_next($html, $pos, $to)) !== null) {
        if ($t === false) {
            $count = 0;
            return $html;
        }
        $end   = isset($t['raw_end']) ? $t['raw_end'] : $t['e'];
        $piece = substr($html, $t['s'], $end - $t['s']);
        if ($t['t'] === 'text') {
            $n     = 0;
            $piece = bulkseme_blk_replace_outside_refs($piece, $find, $replace, $case, $n, $budget);
            if ($piece === null) {
                $count = 0;
                return null;
            }
            $count += $n;
        }
        $out .= $piece;
    }
    return $out;
}

/**
 * Replace $find in a piece of text, but never where a match would begin or end
 * inside a character reference ("amp" in "&amp;"): that would change text the
 * reader never saw. References a browser reads without their ";" count too.
 */
function bulkseme_blk_replace_outside_refs($text, $find, $replace, $case, &$count, &$budget = null) {
    $count = 0;
    if ($find === '' || strpos($text, '&') === false) {
        if ($find !== '') {
            $text = $case ? str_replace($find, $replace, $text, $count) : str_ireplace($find, $replace, $text, $count);
        }
        return $text;
    }
    $refs = [];
    $from = 0;
    while (preg_match('/&(?:#[xX][0-9a-fA-F]+|#[0-9]+|[a-zA-Z][a-zA-Z0-9]*);?/', $text, $m, PREG_OFFSET_CAPTURE, $from) === 1) {
        $refs[] = [$m[0][1], $m[0][1] + strlen($m[0][0])];
        $from   = $m[0][1] + strlen($m[0][0]);
    }
    // Matches only move forward, so each check moves its own pointer through $refs once.
    $nr     = count($refs);
    $inside = function ($x, &$k) use ($refs, $nr) {
        while ($k < $nr && $refs[$k][1] <= $x) {
            $k++;
        }
        return $k < $nr && $refs[$k][0] < $x && $x < $refs[$k][1];
    };
    $k1  = 0;
    $k2  = 0;
    $out = '';
    $pos = 0;
    $at  = 0;
    $len = strlen($find);
    // Lower-cased once for a case-insensitive search (stripos() copies the text on every call before PHP 8.2).
    $hay  = $case ? $text : strtolower($text);
    $need = $case ? $find : strtolower($find);
    while (($hit = strpos($hay, $need, $at)) !== false) {
        $in_start = $inside($hit, $k1);
        if ($in_start || $inside($hit + $len, $k2)) {
            // Go on past the reference the match started in, or to where it could end past the one it ended in.
            $at = $in_start ? $refs[$k1][1] : max($hit + 1, $refs[$k2][1] - $len);
            if ($budget !== null && --$budget < 0) {
                return null; // too many near misses: the caller refuses rather than spend the time
            }
            continue;
        }
        $out  .= substr($text, $pos, $hit - $pos) . $replace;
        $pos   = $hit + $len;
        $at    = $pos;
        $count++;
    }
    return $out . substr($text, $pos);
}

/** POST /content/replace with scope=text on a block or classic page. */
function bulkseme_blk_rest_replace($post, array $det, $find, $replace, $case, $dry_run, WP_REST_Request $req) {
    $doc   = (string) $post->post_content;
    $model = bulkseme_blk_model($doc);
    if (is_wp_error($model)) {
        return $model;
    }
    $locked = bulkseme_blk_locked_by($post->ID);
    if ($locked !== null && !$req->get_param('force')) {
        return new WP_Error('locked', '"' . $locked . '" has this page open in the editor, and saving there would undo this change; pass force=1 to write anyway', ['status' => 423]);
    }
    $f       = htmlspecialchars($find, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $r       = htmlspecialchars($replace, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $updates = [];
    $matches = [];
    $budget  = 10000; // near misses inside character references this request may step over
    foreach ($model['slots'] as $slot) {
        if ($slot['kind'] !== 'text') {
            continue;
        }
        $count = 0;
        $new   = bulkseme_blk_replace_in_text($slot['text'], $f, $r, $case, $count, $budget);
        if ($new === null) {
            return new WP_Error('invalid_payload', 'find keeps matching inside character references on this page (such as "amp" in "&amp;"); use a more specific find string', ['status' => 400]);
        }
        if ($count > 0 && $new !== $slot['text']) {
            $updates[] = ['el' => $slot['el'], 'setting' => $slot['setting'], 'value' => $new];
            $matches[] = ['el' => $slot['el'], 'setting' => $slot['setting'], 'block' => $slot['block'], 'occurrences' => $count, 'before' => $slot['text'], 'after' => $new];
        }
    }
    $base = ['id' => (int) $post->ID, 'builder' => $det['builder'], 'scope' => 'text', 'dry_run' => (bool) $dry_run];
    if (!$updates) {
        return $base + ['matched_nodes' => 0, 'changed' => 0, 'matches' => [], 'data_hash' => md5($doc)];
    }
    if (count($updates) > 100) {
        return new WP_Error('too_many', 'find matched ' . count($updates) . ' nodes (max 100); use a more specific find string', ['status' => 400]);
    }
    list($results, $new, $changed, $expect) = bulkseme_blk_apply($doc, $model, $updates, false, true);
    $out = bulkseme_blk_commit($post, $det, $doc, $new, $model, $results, $changed, $expect, $dry_run);
    if (is_wp_error($out)) {
        return $out;
    }
    $out['scope']         = 'text';
    $out['matched_nodes'] = count($matches);
    $out['matches']       = $matches;
    return $out;
}
