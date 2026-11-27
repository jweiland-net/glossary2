<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/glossary2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Glossary2\Tests\Functional\Controller;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class GlossaryControllerTest extends FunctionalTestCase
{
    private const PLUGIN_PREFIX = 'tx_glossary2_glossary';

    protected array $testExtensionsToLoad = [
        'jweiland/glossary2',
    ];

    protected array $configurationToUseInTestInstance = [
        'FE' => [
            'cacheHash' => [
                'enforceValidation' => false,
            ],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Frontend/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/tx_glossary2_domain_model_glossary.csv');
        $this->get(SiteWriter::class)->write('website', [
            'rootPageId' => 1,
            'base' => '/',
            'languages' => [
                [
                    'languageId' => 0,
                    'title' => 'English',
                    'navigationTitle' => 'English',
                    'enabled' => true,
                    'base' => '/',
                    'locale' => 'en_US.UTF-8',
                    'flag' => 'us',
                    'typo3Language' => 'default',
                    'hreflang' => 'en-US',
                    'direction' => 'ltr',
                ],
            ],
        ]);
        $this->setUpFrontendRootPage(
            1,
            [
                'constants' => ['EXT:glossary2/Tests/Functional/Fixtures/Frontend/constants.typoscript'],
                'setup' => ['EXT:glossary2/Tests/Functional/Fixtures/Frontend/setup.typoscript'],
            ],
        );
    }

    #[Test]
    public function listActionShowsGlossaryEntriesAndLetterNavigation(): void
    {
        $response = $this->executeFrontendSubRequest(new InternalRequest('https://website.local/?id=1'));
        $content = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Apple', $content);
        self::assertStringContainsString('Purple', $content);
        self::assertStringContainsString('<nav class="nav">', $content);
    }

    #[Test]
    public function listActionFiltersByValidLetter(): void
    {
        $response = $this->executeFrontendSubRequest(
            new InternalRequest('https://website.local/?id=1&' . self::PLUGIN_PREFIX . '[letter]=a'),
        );
        $content = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Apple', $content);
        self::assertStringNotContainsString('Purple', $content);
        self::assertStringNotContainsString('The requested letter is not valid', $content);
    }

    #[Test]
    public function listActionIgnoresInvalidLetterAndShowsFlashMessage(): void
    {
        $response = $this->executeFrontendSubRequest(
            new InternalRequest('https://website.local/?id=1&' . self::PLUGIN_PREFIX . '[letter]=%25'),
        );
        $content = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('The requested letter is not valid', $content);
        self::assertStringContainsString('Apple', $content);
        self::assertStringContainsString('Purple', $content);
    }

    #[Test]
    public function listActionIgnoresTooLongLetterAndShowsFlashMessage(): void
    {
        $response = $this->executeFrontendSubRequest(
            new InternalRequest('https://website.local/?id=1&' . self::PLUGIN_PREFIX . '[letter]=abcdefghijkl'),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('The requested letter is not valid', (string)$response->getBody());
    }

    #[Test]
    public function showActionShowsGlossaryEntry(): void
    {
        $response = $this->executeFrontendSubRequest($this->getShowRequest(1));
        $content = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Apple', $content);
        self::assertStringContainsString('Back to list', $content);
    }

    #[Test]
    public function showActionWithUnknownGlossaryRespondsWithNotFound(): void
    {
        $response = $this->executeFrontendSubRequest($this->getShowRequest(99999));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('The requested glossary entry does not exist.', (string)$response->getBody());
    }

    #[Test]
    public function showActionWithHiddenGlossaryRespondsWithNotFound(): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_glossary2_domain_model_glossary')
            ->insert(
                'tx_glossary2_domain_model_glossary',
                ['uid' => 100, 'pid' => 12, 'title' => 'Hidden entry', 'hidden' => 1],
            );

        $response = $this->executeFrontendSubRequest($this->getShowRequest(100));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringNotContainsString('Hidden entry', (string)$response->getBody());
    }

    #[Test]
    public function showActionWithoutGlossaryRespondsWithNotFound(): void
    {
        $response = $this->executeFrontendSubRequest(
            new InternalRequest(
                'https://website.local/?id=1&' . self::PLUGIN_PREFIX . '[controller]=Glossary&'
                . self::PLUGIN_PREFIX . '[action]=show',
            ),
        );

        self::assertSame(404, $response->getStatusCode());
    }

    private function getShowRequest(int $glossaryUid): InternalRequest
    {
        return new InternalRequest(
            'https://website.local/?id=1&' . self::PLUGIN_PREFIX . '[controller]=Glossary&'
            . self::PLUGIN_PREFIX . '[action]=show&' . self::PLUGIN_PREFIX . '[glossary]=' . $glossaryUid,
        );
    }
}
