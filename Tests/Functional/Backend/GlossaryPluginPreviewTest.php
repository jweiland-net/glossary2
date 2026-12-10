<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/glossary2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Glossary2\Tests\Functional\Backend;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class GlossaryPluginPreviewTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'jweiland/glossary2',
    ];

    #[Test]
    public function previewWithoutStartingPointShowsWarning(): void
    {
        $content = $this->renderPreview(['pages' => [], 'pi_flexform' => []]);

        self::assertStringContainsString('No starting point selected', $content);
        self::assertStringContainsString('callout-warning', $content);
    }

    #[Test]
    public function previewWithStartingPointShowsNoWarning(): void
    {
        $content = $this->renderPreview(['pages' => [12], 'pi_flexform' => []]);

        self::assertStringNotContainsString('No starting point selected', $content);
        self::assertStringContainsString('Detail Page Uid', $content);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function renderPreview(array $record): string
    {
        $request = (new ServerRequest('https://www.example.com/typo3/'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);

        $view = $this->get(ViewFactoryInterface::class)->create(
            new ViewFactoryData(
                templatePathAndFilename: 'EXT:glossary2/Resources/Private/Templates/PluginPreview/GlossaryPluginPreview.fluid.html',
                request: $request,
            ),
        );
        $view->assign('record', $record);

        return $view->render();
    }
}
