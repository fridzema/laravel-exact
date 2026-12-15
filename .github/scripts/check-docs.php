<?php

declare(strict_types=1);

/*
 * Checks the Markdown files tracked by git: every relative link points at a file that
 * exists, every #fragment at a heading of its target, and every ```php block parses.
 *
 * Run it from the repository root: php .github/scripts/check-docs.php
 *
 * A block that starts with a config entry, such as 'routes' => [ ... ], is checked
 * inside an array, the way it appears in a config file.
 */

$files = array_values(array_filter(explode("\n", (string) shell_exec('git ls-files "*.md"'))));
$documents = [];
$errors = [];
$links = 0;
$blocks = 0;

foreach ($files as $file) {
    $documents[$file] = parseMarkdown((string) file_get_contents($file));
}

foreach ($documents as $file => $document) {
    foreach ($document['links'] as [$line, $target]) {
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1) {
            continue; // https:, mailto: and other absolute links
        }

        $links++;
        [$path, $fragment] = array_pad(explode('#', $target, 2), 2, '');
        $resolved = $path === '' ? $file : normalizePath(dirname($file).'/'.rawurldecode($path));

        if (! file_exists($resolved)) {
            $errors[] = [$file, $line, "Link to a missing file: {$target}"];

            continue;
        }

        if ($fragment === '' || ! str_ends_with($resolved, '.md')) {
            continue;
        }

        $documents[$resolved] ??= parseMarkdown((string) file_get_contents($resolved));

        if (! in_array($fragment, $documents[$resolved]['anchors'], true)) {
            $errors[] = [$file, $line, "Link to a missing heading: {$target}"];
        }
    }

    foreach ($document['php'] as [$line, $code]) {
        $blocks++;
        $first = preg_replace('/^(\s*(\/\/[^\n]*)?\n)*/', '', $code);
        $source = str_starts_with(ltrim($code), '<?php') ? $code : "<?php\n{$code}";

        if (str_starts_with((string) $first, "'")) {
            $source = "<?php\n\$config = [\n{$code}\n];\n";
        }

        try {
            PhpToken::tokenize($source, TOKEN_PARSE);
        } catch (ParseError $error) {
            $errors[] = [$file, $line, 'PHP block does not parse: '.$error->getMessage()];
        }
    }
}

foreach ($errors as [$file, $line, $message]) {
    echo getenv('GITHUB_ACTIONS') === 'true'
        ? "::error file={$file},line={$line}::{$message}\n"
        : "{$file}:{$line}: {$message}\n";
}

printf("%d files, %d relative links, %d PHP blocks, %d problems\n", count($files), $links, $blocks, count($errors));

exit($errors === [] ? 0 : 1);

/**
 * @return array{anchors: list<string>, links: list<array{int, string}>, php: list<array{int, string}>}
 */
function parseMarkdown(string $markdown): array
{
    $document = ['anchors' => [], 'links' => [], 'php' => []];
    $fence = null;
    $counts = [];

    foreach (explode("\n", $markdown) as $index => $text) {
        $line = $index + 1;

        if ($fence !== null) {
            if (preg_match('/^\s*'.preg_quote($fence['marker'], '/').'+\s*$/', $text) === 1) {
                if ($fence['language'] === 'php') {
                    $document['php'][] = [$fence['line'], implode("\n", $fence['lines'])];
                }
                $fence = null;
            } else {
                $fence['lines'][] = preg_replace('/^ {0,'.$fence['indent'].'}/', '', $text);
            }

            continue;
        }

        if (preg_match('/^( *)(`{3,}|~{3,})\s*([\w-]*)/', $text, $match) === 1) {
            $fence = ['marker' => $match[2], 'indent' => strlen($match[1]), 'language' => strtolower($match[3]), 'line' => $line, 'lines' => []];

            continue;
        }

        $prose = (string) preg_replace('/`[^`]*`/', '', $text);

        if (preg_match('/^#{1,6}\s+(.+?)\s*#*\s*$/', $text, $match) === 1) {
            $slug = slug($match[1]);
            $count = $counts[$slug] ?? 0;
            $counts[$slug] = $count + 1;
            $document['anchors'][] = $count === 0 ? $slug : "{$slug}-{$count}";
        }

        preg_match_all('/\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $prose, $matches);

        foreach ($matches[1] as $target) {
            $document['links'][] = [$line, $target];
        }
    }

    return $document;
}

/**
 * The anchor GitHub gives a heading.
 */
function slug(string $heading): string
{
    $text = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $heading);
    $text = mb_strtolower(str_replace('`', '', $text));
    $text = (string) preg_replace('/[^\p{L}\p{M}\p{N}\p{Pc}\- ]/u', '', $text);

    return str_replace(' ', '-', $text);
}

function normalizePath(string $path): string
{
    $parts = [];

    foreach (explode('/', $path) as $part) {
        if ($part === '..') {
            array_pop($parts);
        } elseif ($part !== '' && $part !== '.') {
            $parts[] = $part;
        }
    }

    return implode('/', $parts);
}
