<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/glossary2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Glossary2\EventListener;

use JWeiland\Glossary2\Domain\Repository\GlossaryRepository;
use JWeiland\Glossary2\Event\PostProcessFluidVariablesEvent;
use JWeiland\Glossary2\Service\GlossaryService;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Utility\ArrayUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[AsEventListener(
    identifier: 'glossary2/add-glossary-event-listener',
    after: 'glossary2/add-paginator-event-listener',
)]
final readonly class AddGlossaryEventListener extends AbstractControllerEventListener
{
    /**
     * @var array<string, mixed>
     */
    public const ALLOWED_CONTROLLER_ACTIONS = [
        'Glossary' => [
            'list',
        ],
    ];

    public function __construct(
        private GlossaryService $glossaryService,
        private GlossaryRepository $glossaryRepository,
    ) {}

    public function __invoke(PostProcessFluidVariablesEvent $event): void
    {
        if ($this->isValidRequest($event)) {
            $event->addFluidVariable(
                'glossary',
                $this->glossaryService->buildGlossary(
                    $this->glossaryRepository->getExtbaseQueryForGlossary(
                        GeneralUtility::intExplode(
                            ',',
                            (string)($event->getSettings()['categories'] ?? ''),
                            true,
                        ),
                    ),
                    $this->getOptions($event),
                    $event->getRequest(),
                ),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getOptions(PostProcessFluidVariablesEvent $event): array
    {
        $options = [
            'extensionName' => 'glossary2',
            'pluginName' => 'glossary',
            'controllerName' => 'Glossary',
            'column' => 'title',
            'settings' => $event->getSettings(),
            'variables' => $event->getFluidVariables(),
        ];

        if (
            isset($event->getSettings()['glossary'])
            && is_array($event->getSettings()['glossary'])
        ) {
            ArrayUtility::mergeRecursiveWithOverrule($options, $event->getSettings()['glossary']);
        }

        return $options;
    }
}
