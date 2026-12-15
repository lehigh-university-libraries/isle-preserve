<?php

declare(strict_types=1);

namespace Drupal\Tests\lehigh_islandora\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\file\FileInterface;
use Drupal\lehigh_islandora\JournalBrowser\JournalBrowserRepository;
use PHPUnit\Framework\Attributes\Group;
use Twig\Environment;
use Twig\Markup;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Renders the real browser template for both supported attachment formats.
 */
#[Group('lehigh_islandora')]
final class SourceBrowserTranscriptionTest extends UnitTestCase {

  /**
   * Text is escaped and PDFs are embedded without the image viewer.
   */
  public function testAttachedTextAndPdf(): void {
    $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'), ['autoescape' => 'html']);
    $twig->addFilter(new TwigFilter('t', static fn(string $text, array $args = []): string => strtr($text, $args)));
    $twig->addFunction(new TwigFunction('path', static fn() => '/search'));
    foreach (['text', 'pdf', 'missing'] as $format) {
      $pdf = $format === 'pdf';
      $html = $twig->render('lehigh-source-browser.html.twig', [
        'browser' => [
          'tab' => 'transcription',
          'source' => ['nid' => 1],
          'selected_issue' => [
            'nid' => 10,
            'transcriptions' => [[
              'is_pdf' => $pdf,
              'unavailable' => $format === 'missing',
              'file_url' => '/private/transcript.pdf',
              'pdf_viewer' => new Markup('<iframe src="/libraries/pdf.js/web/viewer.html?file=%2Fprivate%2Ftranscript.pdf"></iframe>', 'UTF-8'),
              'node_title' => 'Diary page',
              'text' => "Literal <brackets>\nSecond line.",
            ],
            ],
          ],
        ],
        // Even a supplied viewer must never appear on the transcription tab.
        'selected_issue_viewer' => '<div id="mirador-forbidden">Image viewer</div>',
      ]);
      $this->assertStringNotContainsString('mirador-forbidden', $html);
      $this->assertStringNotContainsString('class="source-browser__viewer"', $html);
      if ($format === 'missing') {
        $this->assertStringContainsString('This transcription file is currently unavailable.', $html);
        $this->assertStringNotContainsString('Literal &lt;brackets&gt;', $html);
      }
      elseif ($pdf) {
        $this->assertStringContainsString('src="/libraries/pdf.js/web/viewer.html?file=%2Fprivate%2Ftranscript.pdf"', $html);
        $this->assertStringContainsString('Open or download the PDF transcription', $html);
      }
      else {
        $this->assertStringContainsString("Literal &lt;brackets&gt;\nSecond line.", $html);
        $this->assertStringNotContainsString('<iframe', $html);
      }
    }
  }

  /**
   * TXT bytes retain whitespace and unreadable files are explicitly reported.
   */
  public function testTextFileReadFailure(): void {
    $path = tempnam(sys_get_temp_dir(), 'browser-transcription-');
    try {
      $text = "  Literal <text>\nSecond line.\n";
      file_put_contents($path, $text);
      $file = $this->createMock(FileInterface::class);
      $file->method('getFileUri')->willReturn($path);
      $file->method('getMimeType')->willReturn('text/plain');
      $repository = (new \ReflectionClass(JournalBrowserRepository::class))->newInstanceWithoutConstructor();
      $read = new \ReflectionMethod($repository, 'readTextFile');
      $this->assertSame($text, $read->invoke($repository, $file));
      unlink($path);
      $this->assertNull($read->invoke($repository, $file));
    }
    finally {
      if (is_file($path)) {
        unlink($path);
      }
    }
  }

}
