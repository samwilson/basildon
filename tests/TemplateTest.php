<?php

declare(strict_types=1);

namespace Samwilson\Basildon\Test;

use PHPUnit\Framework\TestCase;
use Samwilson\Basildon\Database;
use Samwilson\Basildon\Site;
use Samwilson\Basildon\Template;

use function file_get_contents;

final class TemplateTest extends TestCase
{
    private Database $db;

    private Site $site;

    public function setUp(): void
    {
        $this->db = new Database();
        $this->site = new Site(__DIR__ . '/test_site');
        $this->db->processSite($this->site);
    }

    /**
     * @covers \Samwilson\Basildon\Template::renderSimple
     */
    public function testRenderSimple(): void
    {
        $tpl = new Template($this->db, $this->site, 'test');
        $page = $this->site->getPages()['/simple'];
        $out = $tpl->renderSimple('tex', $page);
        self::assertSame('
\documentclass{article}
\usepackage{graphicx}

\begin{document}

The body text.



\end{document}

', $out);
    }

    /**
     * @covers \Samwilson\Basildon\Template::render
     */
    public function testShortcodes(): void
    {
        $tpl = new Template($this->db, $this->site, 'test');
        $page = $this->site->getPages()['/shortcodes'];
        $tpl->render($page);
        $texFile = __DIR__ . '/test_site/cache/tex/shortcodes.tex';
        self::assertFileExists($texFile);
        $out = file_get_contents($texFile);
        self::assertSame("
\documentclass{article}
\usepackage{graphicx}

\begin{document}

\\emph{Test \\textsc{shortcodes}.} A file from Wikimedia Commons:



\begin{figure}
\begin{center}
\includegraphics[width=\linewidth]{_urls/23f8c94cac3408cdf6b393d9da6c6abd.png}
\caption{ A temporary file for testing of correct rendering of PNG image files. }
\\end{center}
\\end{figure}

There are 4 pages.




\\end{document}

", $out);
    }

    /**
     * @covers \Samwilson\Basildon\Template::getFormats()
     */
    public function testGetFormats(): void
    {
        $tpl = new Template($this->db, $this->site, 'test');
        $this->assertSame(['tex'], $tpl->getFormats());
    }
}
