<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Test\Unit\Classification;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Classification\Matcher;
use KramKit\ProductFeed\Model\Classification\Reranker;
use KramKit\ProductFeed\Model\Classification\Taxonomy;
use KramKit\ProductFeed\Model\Classification\Workflow;
use KramKit\ProductFeed\Model\Enrichment\Supplement;
use KramKit\ProductFeed\Model\Profiles;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class ClassificationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/category-review-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        mkdir($this->directory . '/kramkit_product_feed', 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/kramkit_product_feed/*') as $file) {
            unlink($file);
        }
        rmdir($this->directory . '/kramkit_product_feed');
        foreach (glob($this->directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testTaxonomySupportsUtf8AndRejectsDuplicateTaxonomyIds(): void
    {
        $file = $this->directory . '/taxonomy.txt';
        $data = "\xef\xbb\xbf# Google taxonomy\r\n20 - Cuisine > Tasses à café\r\n\r\n30 - Cuisine > Gobelets\r\n";
        file_put_contents($file, $data);
        $taxonomy = new Taxonomy();
        $result = $taxonomy->load($file);
        self::assertSame(hash('sha256', $data), $result['sha256']);
        self::assertSame(['Cuisine', 'Tasses à café'], $result['categories'][20]);
        file_put_contents($file, "20 - Cuisine > Gobelets\n", FILE_APPEND);
        $this->expectException(LocalizedException::class);
        $taxonomy->load($file);
    }

    public function testMatcherUsesCategoryEvidenceAndAbstainsWhereSupportIsIncompleteOrAmbiguous(): void
    {
        $matcher = new Matcher([
            10 => ['Kitchen', 'Coffee Makers'],
            20 => ['Kitchen', 'Coffee Cups'],
            30 => ['Sports', 'Pumps'],
            40 => ['Garden', 'Pumps'],
            50 => ['Cuisine', 'Tasses à café'],
        ]);
        self::assertSame(['status' => 'matched', 'id' => '10'], $matcher->match(['title' => 'Manual coffee maker']));
        self::assertSame(['status' => 'matched', 'id' => '20'], $matcher->match(['title' => 'Porcelain', 'product_type' => 'Kitchen > Coffee Cups']));
        self::assertSame(['status' => 'matched', 'id' => '50'], $matcher->match(['title' => "TASSES À CAFE\u{0301}"]));
        self::assertSame(['status' => 'insufficient_evidence'], $matcher->match(['title' => 'Coffee']));
        self::assertSame(['status' => 'insufficient_evidence'], $matcher->match(['title' => 'Spare cord for coffee maker']));
        self::assertSame(['status' => 'insufficient_evidence'], $matcher->match(['title' => 'Accessory', 'description' => 'Fits a coffee maker']));
        $ambiguous = $matcher->match(['title' => 'Pump', 'brand' => 'Garden']);
        self::assertSame('ambiguous', $ambiguous['status']);
        self::assertEqualsCanonicalizing(['30', '40'], array_column($ambiguous['shortlist']['candidates'], 'id'));
    }

    public function testWorkflowProducesAnImportableReviewWithoutChangingAnyPublication(): void
    {
        [$workflow, $taxonomy, $offers] = $this->workflow();
        $before = hash_file('sha256', $offers);
        $path = $this->directory . '/review.csv';
        $result = $workflow->run(15, $taxonomy, $path, 10, false);
        self::assertSame(4, $result['offers_reviewed']);
        self::assertSame(1, $result['suggestions']);
        self::assertSame(1, $result['counts']['invalid_sku']);
        self::assertSame(1, $result['counts']['already_categorized']);
        self::assertSame(1, $result['counts']['insufficient_evidence']);
        $csv = file_get_contents($path);
        self::assertSame("\"sku\",\"google_product_category\"\r\n\"007\",\"10\"\r\n", $csv);
        $supplement = new Supplement(['supplement_data' => $csv, 'channel' => 'google']);
        self::assertSame('10', $supplement->apply(['id' => '007'])['google_product_category']);
        self::assertSame($before, hash_file('sha256', $offers));
        try {
            $workflow->run(15, $taxonomy, $path, 10, false);
            self::fail('Expected existing file protection.');
        } catch (LocalizedException) {
            self::assertSame($csv, file_get_contents($path));
        }
    }

    public function testPagingKeepsTheTaxonomyAndPublicationFixed(): void
    {
        [$workflow, $taxonomy] = $this->workflow();
        $first = $workflow->run(15, $taxonomy, $this->directory . '/1.csv', 2, false);
        self::assertSame(2, $first['offers_reviewed']);
        self::assertSame(1, $first['suggestions']);
        self::assertNotEmpty($first['next_cursor']);
        $second = $workflow->run(15, $taxonomy, $this->directory . '/2.csv', 2, false, $first['next_cursor']);
        self::assertSame(2, $second['offers_reviewed']);
        self::assertSame(1, $second['counts']['already_categorized']);
        self::assertSame(0, $second['counts']['unrecognized_category']);
        self::assertNull($second['next_cursor']);
        foreach (['13.' . substr($first['next_cursor'], 3), '12.' . $first['taxonomy_sha256'] . '.1'] as $cursor) {
            try {
                $workflow->run(15, $taxonomy, $this->directory . '/no.csv', 1, false, $cursor);
                self::fail('An invalid continuation was accepted.');
            } catch (LocalizedException) {
                self::assertFileDoesNotExist($this->directory . '/no.csv');
            }
        }
        file_put_contents($taxonomy, "10 - Kitchen > Coffee Makers\n");
        $review = $workflow->run(15, $taxonomy, $this->directory . '/review.csv', 10, false);
        self::assertSame(1, $review['counts']['unrecognized_category']);
        self::assertSame(['M-63'], $review['unrecognized_category_skus']);
        self::assertSame(1, $review['suggestions']);
        $this->expectException(LocalizedException::class);
        $workflow->run(15, $taxonomy, $this->directory . '/no.csv', 2, false, $first['next_cursor']);
    }

    public function testWorkflowRefusesTamperedPublication(): void
    {
        [$workflow, $taxonomy, $offers] = $this->workflow();
        touch($offers);
        file_put_contents($offers, "{}\n", FILE_APPEND);
        $path = $this->directory . '/review.csv';
        try {
            $workflow->run(15, $taxonomy, $path, 10, false);
            self::fail('Expected publication hash validation.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString('current publication could not be verified', $error->getMessage());
            self::assertFileDoesNotExist($path);
        }
    }

    private function workflow(): array
    {
        $directory = $this->createMock(DirectoryList::class);
        $directory->method('getPath')->with(DirectoryList::VAR_DIR)->willReturn($this->directory);
        $artifacts = new Artifacts($directory);
        $taxonomyPath = $this->directory . '/taxonomy.txt';
        file_put_contents($taxonomyPath, "10 - Kitchen > Coffee Makers\n20 - Kitchen > Coffee Cups\n");
        $offersPath = $artifacts->path(12, 'offers.jsonl');
        $feedPath = $artifacts->path(12, 'feed.xml');
        file_put_contents($offersPath, implode("\n", [
            '{"id":"007","title":"Compact coffee maker"}',
            '{"id":"+SUM(1,2)","title":"Coffee maker"}',
            '{"id":"M-63","title":"Coffee maker","google_product_category":"20"}',
            '{"id":"M-64","title":"Coffee"}',
        ]) . "\n");
        file_put_contents($feedPath, '<feed/>');
        $definition = ['channel' => 'google', 'store_id' => 1, 'format' => 'xml'];
        $run = [
            'id' => '12', 'profile_id' => '15', 'revision' => '2', 'status' => 'published',
            'summary' => $definition + ['feed_hash' => hash_file('sha256', $feedPath), 'offers_hash' => hash_file('sha256', $offersPath)],
        ];
        $profile = ['id' => '15', 'published_id' => '12', 'revision' => '2', 'definition' => $definition];
        $profiles = $this->createMock(Profiles::class);
        $profiles->method('locked')->willReturnCallback(static fn(int $id, callable $action): mixed => $action($profile));
        $profiles->method('run')->with(12)->willReturn($run);
        $reranker = $this->createMock(Reranker::class);
        $reranker->expects(self::never())->method('choose');
        return [new Workflow($profiles, $artifacts, new Taxonomy(), $reranker), $taxonomyPath, $offersPath];
    }
}
