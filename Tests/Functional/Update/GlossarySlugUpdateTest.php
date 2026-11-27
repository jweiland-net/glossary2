<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/glossary2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Glossary2\Tests\Functional\Update;

use JWeiland\Glossary2\Update\GlossarySlugUpdate;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class GlossarySlugUpdateTest extends FunctionalTestCase
{
    private const TABLE = 'tx_glossary2_domain_model_glossary';

    protected array $testExtensionsToLoad = [
        'jweiland/glossary2',
    ];

    #[Test]
    public function updateNecessaryWithoutRecordsReturnsFalse(): void
    {
        self::assertFalse(
            $this->getSubject()->updateNecessary(),
        );
    }

    #[Test]
    public function updateNecessaryWithEmptySlugReturnsTrue(): void
    {
        $this->insertGlossary(1, 'Apple', '');

        self::assertTrue(
            $this->getSubject()->updateNecessary(),
        );
    }

    #[Test]
    public function updateNecessaryWithNullSlugReturnsTrue(): void
    {
        $this->insertGlossary(1, 'Apple', null);

        self::assertTrue(
            $this->getSubject()->updateNecessary(),
        );
    }

    #[Test]
    public function executeUpdateFillsEmptySlugsAndKeepsExistingSlugs(): void
    {
        $this->insertGlossary(1, 'Apple Pie', '');
        $this->insertGlossary(2, 'Banana', 'my-own-slug');

        $subject = $this->getSubject();

        self::assertTrue($subject->executeUpdate());
        self::assertSame('apple-pie', $this->getSlug(1));
        self::assertSame('my-own-slug', $this->getSlug(2));
        self::assertFalse($subject->updateNecessary());
    }

    #[Test]
    public function executeUpdateCreatesUniqueSlugsForEqualTitles(): void
    {
        $this->insertGlossary(1, 'Apple', '');
        $this->insertGlossary(2, 'Apple', '');

        $this->getSubject()->executeUpdate();

        $slugs = [$this->getSlug(1), $this->getSlug(2)];
        sort($slugs);

        self::assertSame(['apple', 'apple-1'], $slugs);
    }

    #[Test]
    public function executeUpdateLogsRecordsWithEmptyTitle(): void
    {
        $logger = $this->createLoggerMock();
        $logger
            ->expects($this->once())
            ->method('notice')
            ->with(
                self::stringContains('title is empty'),
                ['uid' => 1],
            );

        $this->insertGlossary(1, '', '');

        self::assertTrue($this->getSubject($logger)->executeUpdate());
        self::assertSame('', $this->getSlug(1));
    }

    #[Test]
    public function executeUpdateLogsIfNoUniqueSlugCanBeFound(): void
    {
        $this->insertGlossary(1, 'Apple', 'apple');
        for ($counter = 1; $counter <= 100; $counter++) {
            $this->insertGlossary($counter + 1, 'Apple', 'apple-' . $counter);
        }
        $this->insertGlossary(500, 'Apple', '');

        $logger = $this->createLoggerMock();
        $logger
            ->expects($this->once())
            ->method('warning')
            ->with(
                self::stringContains('Could not find a unique slug'),
                ['uid' => 500, 'slug' => 'apple-100'],
            );

        self::assertTrue($this->getSubject($logger)->executeUpdate());
    }

    private function createLoggerMock(): LoggerInterface&MockObject
    {
        return $this->createMock(LoggerInterface::class);
    }

    private function getSubject(?LoggerInterface $logger = null): GlossarySlugUpdate
    {
        return new GlossarySlugUpdate(
            GeneralUtility::makeInstance(ConnectionPool::class),
            $logger ?? new NullLogger(),
        );
    }

    private function insertGlossary(int $uid, string $title, ?string $slug): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable(self::TABLE)
            ->insert(self::TABLE, [
                'uid' => $uid,
                'pid' => 12,
                'title' => $title,
                'path_segment' => $slug,
            ]);
    }

    private function getSlug(int $uid): string
    {
        return (string)GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable(self::TABLE)
            ->select(['path_segment'], self::TABLE, ['uid' => $uid])
            ->fetchOne();
    }
}
