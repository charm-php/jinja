<?php
namespace Charm\Jinja;

/** @internal text filters that are longer than a line: urlize, wordwrap, filesizeformat */
final class Text
{
    private const HTTP = '~^(?:(?:https?://|www\.)(?:(?:[\w%-]+\.)+)?(?:[a-z]{2,63}|xn--[\w%]{2,59})|(?:[\w%-]{2,63}\.)+(?:com|net|int|edu|gov|org|info|mil)|https?://(?:(?:\d{1,3})(?:\.\d{1,3}){3}|\[(?:[\da-f]{0,4}:){2}(?:[\da-f]{0,4}:?){1,6}\]))(?::\d{1,5})?(?:[/?#]\S*)?$~iu';

    /** links in text: http(s):// and www. URLs, email addresses, mailto:, and the given extra schemes; the text is HTML-escaped */
    public static function urlize(string $text, ?int $trim, ?string $rel, ?string $target, array $schemes): string
    {
        $trimUrl = fn(string $x) => $trim !== null && mb_strlen($x) > $trim ? mb_substr($x, 0, $trim) . '...' : $x;
        $words = preg_split('/(\s+)/u', Markup::escape($text)->text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $relAttr = $rel ? ' rel="' . Markup::escape($rel)->text . '"' : '';
        $targetAttr = $target ? ' target="' . Markup::escape($target)->text . '"' : '';
        foreach ($words as $i => $word) {
            [$head, $middle, $tail] = ['', $word, ''];
            if (preg_match('/^(?:[(<]|&lt;)+/', $middle, $m)) { $head = $m[0]; $middle = substr($middle, strlen($m[0])); }
            if (preg_match('/(?:[)>.,\n]|&gt;)+$/', $middle, $m, PREG_OFFSET_CAPTURE)) { $tail = $m[0][0]; $middle = substr($middle, 0, $m[0][1]); }
            foreach ([['(', ')'], ['<', '>'], ['&lt;', '&gt;']] as [$s, $e]) {
                $start = substr_count($middle, $s);
                if ($start <= substr_count($middle, $e)) continue;
                for ($k = min($start, substr_count($tail, $e)); $k > 0; $k--) {
                    $end = strpos($tail, $e) + strlen($e);
                    $middle .= substr($tail, 0, $end);
                    $tail = substr($tail, $end);
                }
            }
            if (preg_match(self::HTTP, $middle)) {
                $href = str_starts_with($middle, 'https://') || str_starts_with($middle, 'http://') ? $middle : "https://$middle";
                $middle = "<a href=\"$href\"$relAttr$targetAttr>" . $trimUrl($middle) . '</a>';
            } elseif (str_starts_with($middle, 'mailto:') && preg_match('/^\S+@\w[\w.-]*\.\w+$/u', substr($middle, 7))) {
                $middle = "<a href=\"$middle\">" . substr($middle, 7) . '</a>';
            } elseif (str_contains($middle, '@') && !str_starts_with($middle, 'www.') && !str_starts_with($middle, '@') && !str_contains($middle, ':') && preg_match('/^\S+@\w[\w.-]*\.\w+$/u', $middle)) {
                $middle = "<a href=\"mailto:$middle\">$middle</a>";
            } else {
                foreach ($schemes as $scheme) if ($middle !== $scheme && str_starts_with($middle, $scheme)) $middle = "<a href=\"$middle\"$relAttr$targetAttr>$middle</a>";
            }
            $words[$i] = $head . $middle . $tail;
        }
        return implode('', $words);
    }

    /** textwrap.wrap() of each line of the text, joined with $wrapstring */
    public static function wordwrap(string $s, int $width, bool $breakLong, string $wrapstring, bool $hyphens): string
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', rtrim($s, "\r\n")) ?: [''] as $line) {
            $chunks = $hyphens
                ? preg_split('/(\s+|(?<=[\w!"\'&.,?])-{2,}(?=\w)|[^\s]+?(?:-(?:(?<=[^\d\W]{2}-)|(?<=[^\d\W]-[^\d\W]-))(?=[^\d\W]-?[^\d\W])|(?=\s|\z)|(?<=[\w!"\'&.,?])(?=-{2,}\w)))/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY)
                : preg_split('/(\s+)/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            $chunks = array_reverse($chunks ?: []);
            $lines = [];
            while ($chunks) {
                $cur = [];
                $len = 0;
                if ($lines && trim(end($chunks)) === '') array_pop($chunks);
                while ($chunks) {
                    $l = mb_strlen(end($chunks));
                    if ($len + $l > $width) break;
                    $cur[] = array_pop($chunks);
                    $len += $l;
                }
                if ($chunks && mb_strlen(end($chunks)) > $width) {
                    $chunk = end($chunks);
                    $space = $width < 1 ? 1 : $width - $len;
                    if ($breakLong) {
                        $endAt = $space;
                        if ($hyphens && mb_strlen($chunk) > $space) {
                            $h = mb_strrpos(mb_substr($chunk, 0, $space), '-');
                            if ($h !== false && $h > 0 && trim(mb_substr($chunk, 0, $h), '-') !== '') $endAt = $h + 1;
                        }
                        $cur[] = mb_substr($chunk, 0, $endAt);
                        $chunks[count($chunks) - 1] = mb_substr($chunk, $endAt);
                    } elseif (!$cur) {
                        $cur[] = array_pop($chunks);
                    }
                }
                if ($cur && trim(end($cur)) === '') array_pop($cur);
                if ($cur) $lines[] = implode('', $cur);
            }
            $out[] = implode($wrapstring, $lines);
        }
        return implode($wrapstring, $out);
    }

    /** 1.0 kB, 976.6 KiB: bytes with decimal (kB, MB) or binary (KiB, MiB) prefixes */
    public static function fileSize(float $bytes, bool $binary): string
    {
        $base = $binary ? 1024 : 1000;
        $prefixes = $binary ? ['KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB', 'ZiB', 'YiB'] : ['kB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];
        if ($bytes == 1) return '1 Byte';
        if ($bytes < $base) return sprintf('%d Bytes', $bytes);
        foreach ($prefixes as $i => $prefix) {
            $unit = $base ** ($i + 2);
            if ($bytes < $unit || $i === count($prefixes) - 1) return sprintf('%.1f %s', $base * $bytes / $unit, $prefix);
        }
    }

    private const LOREM = 'a ac accumsan ad adipiscing aenean aliquam aliquet amet ante aptent arcu at auctor augue bibendum blandit class commodo condimentum congue consectetuer consequat conubia convallis cras cubilia cum curabitur curae cursus dapibus diam dictum dictumst dignissim dis dolor donec dui duis egestas eget eleifend elementum elit enim erat eros est et etiam eu euismod facilisi facilisis fames faucibus felis fermentum feugiat fringilla fusce gravida habitant habitasse hac hendrerit hymenaeos iaculis id imperdiet in inceptos integer interdum ipsum justo lacinia lacus laoreet lectus leo libero ligula litora lobortis lorem luctus maecenas magna magnis malesuada massa mattis mauris metus mi molestie mollis montes morbi mus nam nascetur natoque nec neque netus nibh nisi nisl non nonummy nostra nulla nullam nunc odio orci ornare parturient pede pellentesque penatibus per pharetra phasellus placerat platea porta porttitor posuere potenti praesent pretium primis proin pulvinar purus quam quis quisque rhoncus ridiculus risus rutrum sagittis sapien scelerisque sed sem semper senectus sit sociis sociosqu sodales sollicitudin suscipit suspendisse taciti tellus tempor tempus tincidunt torquent tortor tristique turpis ullamcorper ultrices ultricies urna ut varius vehicula vel velit venenatis vestibulum vitae vivamus viverra volutpat vulputate';

    /** n paragraphs of lorem ipsum (random, as jinja2's lipsum()) */
    public static function lipsum(int $n, bool $html, int $min, int $max): string
    {
        $words = explode(' ', self::LOREM);
        $result = [];
        for ($i = 0; $i < $n; $i++) {
            $cap = true; $lastComma = $lastStop = 0; $last = null; $p = [];
            $count = random_int($min, max($min, $max - 1));
            for ($idx = 0; $idx < $count; $idx++) {
                do { $word = $words[array_rand($words)]; } while ($word === $last);
                $last = $word;
                if ($cap) { $word = ucfirst($word); $cap = false; }
                if ($idx - random_int(3, 7) > $lastComma) { $lastComma = $idx; $lastStop += 2; $word .= ','; }
                if ($idx - random_int(10, 19) > $lastStop) { $lastComma = $lastStop = $idx; $word .= '.'; $cap = true; }
                $p[] = $word;
            }
            $s = implode(' ', $p);
            $result[] = str_ends_with($s, ',') ? substr($s, 0, -1) . '.' : (str_ends_with($s, '.') ? $s : $s . '.');
        }
        return $html ? implode("\n", array_map(fn($x) => "<p>$x</p>", $result)) : implode("\n\n", $result);
    }
}
