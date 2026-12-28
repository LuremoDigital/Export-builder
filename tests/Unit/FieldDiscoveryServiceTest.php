<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\services\FieldDiscoveryService;
use PHPUnit\Framework\TestCase;

final class FieldDiscoveryServiceTest extends TestCase
{
    public function testEagerLoadPathsStayMinimalAndUnique(): void
    {
        $service = new FieldDiscoveryService();

        $paths = $service->getEagerLoadPaths([
            'author.email',
            'customer.email',
            'relatedArticles.title',
            'relatedArticles.slug',
            'matrixField.copy.heading',
            'transactions.refund.success.paymentAmount',
            'section.handle',
            'site.handle',
        ]);

        self::assertSame(
            ['author', 'customer', 'relatedArticles', 'matrixField', 'transactions'],
            $paths
        );
    }

    public function testOnlyFieldsThatSupportItAreEagerLoaded(): void
    {
        $paths = (new FieldDiscoveryService())->getEagerLoadPaths(
            ['summary', 'title', 'topics', 'author', 'link.url'],
            ['summary' => false, 'topics' => true, 'link' => false]
        );

        self::assertSame(['topics', 'author'], $paths);
    }
}
