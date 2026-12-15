<?php

declare(strict_types=1);

namespace Nebula\CspUtilities\Test\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * No storefront `<style>` element ships unless it is one of the three the policy is built for.
 *
 * The storefront `style-src` has no `'unsafe-inline'`, so every `<style>` element needs a sha256
 * registered while it renders (and replayed on a page cache hit, #985). Three are irreducible:
 * the root variables, the authored CMS CSS and the `[x-cloak]` rule. A fourth renders, reads
 * correctly in the template, and is inert in the browser. Nothing in review makes that visible,
 * so this scan fails instead (#1159).
 *
 * The allowlist is by location: one file, one way of emitting (a literal tag or a
 * `renderTag('style', …)` call), exactly one occurrence. Adding a second element to an allowed
 * file fails just like adding one anywhere else, and an entry that no longer matches fails too,
 * so the list cannot outlive the code it excuses.
 *
 * Scope is every phtml and PHP file under src/ outside tests, vendor, console commands and
 * admin code. Console output never reaches a browser. Admin is uncached and renders a nonce
 * through SecureHtmlRenderer, so its elements are not this policy's concern. Comments are skipped, so docblocks that name `<style>` do not count.
 *
 * How it relates to the two other checks, so none of them is read as covering the others:
 * - `siteation:nft:csp-audit` reports `inline-style-tag` in templates as advisory and never
 *   fails `--strict` on it. This test is the blocking gate for the same construct, with an
 *   allowlist the audit does not have.
 * - #186 checks the rendered page at runtime for a blocked `<style>`. It catches what source
 *   cannot show (merchant content, third party modules); this catches ours before it merges.
 */
final class StyleElementGuardTest extends TestCase
{
    private const LITERAL = 'literal';
    private const RENDER_TAG = 'renderTag';

    /** @var list<array{path: string, kind: string, reason: string}> */
    private const ALLOWED = [
        [
            'path' => 'src/magento2-theme-storefront/Magento_Theme/templates/partials/theme-head.phtml',
            'kind' => self::RENDER_TAG,
            'reason' => 'Root variables (ThemeHead::rootVarsCss): merchant skin and brand colours are runtime config.',
        ],
        [
            'path' => 'src/magento2-theme-storefront/Magento_Theme/templates/root.phtml',
            'kind' => self::LITERAL,
            'reason' => '[x-cloak] rule: byte constant, hashed in csp_whitelist.xml, inline to hide before CSS loads.',
        ],
    ];

    public function testNoStyleElementOutsideTheAllowedBlocks(): void
    {
        $root = dirname(__DIR__, 4);
        $unexpected = [];
        $matched = array_fill(0, count(self::ALLOWED), 0);

        foreach ($this->scannedFiles($root . '/src') as $file) {
            $relative = substr($file, strlen($root) + 1);
            foreach ($this->findStyleElements((string) file_get_contents($file)) as [$kind, $line]) {
                $entry = $this->allowedEntry($relative, $kind);
                if ($entry !== null && $matched[$entry] === 0) {
                    $matched[$entry]++;
                    continue;
                }
                $unexpected[] = sprintf('%s:%d (%s)', $relative, $line, $kind);
            }
        }

        self::assertSame(
            [],
            $unexpected,
            "A <style> element outside the three allowed blocks is blocked by the storefront style-src.\n"
            . 'Use a class, a custom property on a style attribute, or a stylesheet instead.'
        );
        foreach (self::ALLOWED as $index => $entry) {
            self::assertSame(1, $matched[$index], sprintf(
                'Allowlist entry %s (%s) matched nothing; remove it or fix its path.',
                $entry['path'],
                $entry['kind']
            ));
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function sources(): iterable
    {
        yield 'literal in markup' => ['<div></div><style>.a{}</style>', [self::LITERAL]];
        yield 'literal with attributes' => ['<STYLE media="print">.a{}</STYLE>', [self::LITERAL]];
        yield 'literal in a PHP string' => ['<?php $html = \'<style>.a{}</style>\';', [self::LITERAL]];
        yield 'literal in a heredoc' => ["<?php \$h = <<<HTML\n<style>{\$css}</style>\nHTML;\n", [self::LITERAL]];
        yield 'renderTag style' => ['<?= $secureRenderer->renderTag(\'style\', [], $css, false) ?>', [self::RENDER_TAG]];
        yield 'renderTag style, double quotes' => ['<?php $r->renderTag( "Style", [], $c );', [self::RENDER_TAG]];
        yield 'renderTag with a variable tag name' => ['<?php $r->renderTag($tag, [], $c);', [self::RENDER_TAG]];
        yield 'renderTag script' => ['<?= $secureRenderer->renderTag(\'script\', [], $js, false) ?>', []];
        yield 'doc comment' => ["<?php\n/** Renders one <style> element. */\n", []];
        yield 'line comment' => ["<?php // no <style> tag here\n", []];
        yield 'template comment' => ['<?php /* injects no <style> */ ?><div></div>', []];
        yield 'closing tag only' => ['</style>', []];
        yield 'style attribute' => ['<div style="color:red"></div>', []];
        yield 'similar element name' => ['<styles></styles>', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('sources')]
    public function testFindsStyleElementsAndIgnoresComments(string $source, array $expected): void
    {
        self::assertSame($expected, array_column($this->findStyleElements($source), 0));
    }

    /**
     * Every `<style>` element a PHP or phtml source can emit, outside comments.
     *
     * @param string $source
     * @return list<array{string, int}> kind and line of each element
     */
    private function findStyleElements(string $source): array
    {
        $found = [];
        $tokens = token_get_all($source);
        foreach ($tokens as $index => $token) {
            if (!is_array($token)) {
                continue;
            }
            [$id, $text, $line] = $token;
            if (in_array($id, [T_INLINE_HTML, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                $count = preg_match_all('/<style(?=[\s>\/])/i', $text);
                for ($i = 0; $i < $count; $i++) {
                    $found[] = [self::LITERAL, $line];
                }
            } elseif (
                $id === T_STRING
                && strcasecmp($text, 'renderTag') === 0
                && $this->firstArgumentMayBeStyle($tokens, $index)
            ) {
                $found[] = [self::RENDER_TAG, $line];
            }
        }

        return $found;
    }

    /**
     * Whether the call after `renderTag` names `style`, or a tag the scan cannot read.
     *
     * @param list<array{int, string, int}|string> $tokens
     * @param int $index position of the `renderTag` token
     * @return bool
     */
    private function firstArgumentMayBeStyle(array $tokens, int $index): bool
    {
        $next = $this->nextSignificant($tokens, $index);
        if ($next === null || $tokens[$next] !== '(') {
            return false;
        }
        $argument = $this->nextSignificant($tokens, $next);
        if ($argument === null) {
            return false;
        }
        $token = $tokens[$argument];
        if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
            return strcasecmp(trim($token[1], '\'"'), 'style') === 0;
        }

        return true;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     * @param int $index
     * @return int|null position of the next token that is not whitespace or a comment
     */
    private function nextSignificant(array $tokens, int $index): ?int
    {
        for ($i = $index + 1, $n = count($tokens); $i < $n; $i++) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param string $path relative to the repository root
     * @param string $kind
     * @return int|null index into ALLOWED
     */
    private function allowedEntry(string $path, string $kind): ?int
    {
        foreach (self::ALLOWED as $index => $entry) {
            if ($entry['path'] === $path && $entry['kind'] === $kind) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param string $directory
     * @return list<string> absolute paths, sorted so failures list in a stable order
     */
    private function scannedFiles(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $file): bool => !$file->isDir()
                    || !in_array($file->getFilename(), ['Test', 'vendor', 'node_modules', 'Console', 'adminhtml', 'Adminhtml'], true)
            )
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (in_array($file->getExtension(), ['php', 'phtml'], true)) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
