<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/glossary2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Glossary2\Controller;

use JWeiland\Glossary2\Domain\Model\Glossary;
use JWeiland\Glossary2\Domain\Repository\GlossaryRepository;
use JWeiland\Glossary2\Event\PostProcessFluidVariablesEvent;
use JWeiland\Glossary2\Service\GlossaryService;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\Controller\ErrorController;

/**
 * Main controller of glossary2 to list and show glossary records
 */
class GlossaryController extends ActionController
{
    public function __construct(
        protected readonly GlossaryRepository $glossaryRepository,
        protected readonly GlossaryService $glossaryService,
        protected readonly ErrorController $errorController,
    ) {}

    public function initializeAction(): void
    {
        // If this value was not set, then it will be filled with 0, but this is bad as
        // UriBuilder accepts 0 as pid. So it's better to set it to null
        if (empty($this->settings['pidOfDetailPage'])) {
            $this->settings['pidOfDetailPage'] = null;
        }
    }

    /**
     * @param string $letter Show only records starting with this letter
     */
    public function listAction(string $letter = ''): ResponseInterface
    {
        $letter = $this->getValidLetter($letter);

        $this->postProcessAndAssignFluidVariables([
            'letter' => $letter,
            'glossaries' => $this->glossaryRepository->searchGlossaries(
                GeneralUtility::intExplode(',', (string)($this->settings['categories'] ?? ''), true),
                $letter,
            ),
        ]);
        return $this->htmlResponse();
    }

    public function showAction(?Glossary $glossary = null): ResponseInterface
    {
        if (!$glossary instanceof Glossary) {
            throw $this->createPageNotFoundException();
        }

        $this->postProcessAndAssignFluidVariables([
            'glossary' => $glossary,
            'letter' => $glossary->getSanitizedFirstLetterOfTitle(),
        ]);
        return $this->htmlResponse();
    }

    /**
     * An unknown, hidden or deleted glossary record fails the mapping of the argument of the show action.
     * Visitors of such links get a 404 instead of an error message.
     */
    protected function errorAction(): ResponseInterface
    {
        if ($this->request->getControllerActionName() === 'show') {
            throw $this->createPageNotFoundException();
        }

        return parent::errorAction();
    }

    /**
     * Invalid letters are ignored (all records will be shown), but the visitor gets informed about it.
     */
    private function getValidLetter(string $letter): string
    {
        $letter = mb_strtolower(trim($letter));
        if ($letter === '' || $this->glossaryRepository->isValidLetter($letter)) {
            return $letter;
        }

        $this->addFlashMessage(
            $this->translate('flashMessage.invalidLetter.message'),
            $this->translate('flashMessage.invalidLetter.title'),
            ContextualFeedbackSeverity::WARNING,
            false,
        );

        return '';
    }

    private function translate(string $key): string
    {
        return LocalizationUtility::translate($key, 'glossary2', request: $this->request) ?? $key;
    }

    private function createPageNotFoundException(): PropagateResponseException
    {
        return new PropagateResponseException(
            $this->errorController->pageNotFoundAction(
                $this->request,
                'The requested glossary entry does not exist.',
            ),
            1764255000,
        );
    }

    /**
     * @param array<string, mixed> $variables
     */
    protected function postProcessAndAssignFluidVariables(array $variables = []): void
    {
        /** @var PostProcessFluidVariablesEvent $event */
        $event = $this->eventDispatcher->dispatch(
            new PostProcessFluidVariablesEvent(
                $this->request,
                $this->settings,
                $variables,
            ),
        );

        $this->view->assign('data', $this->getContentObjectData());
        $this->view->assignMultiple($event->getFluidVariables());
    }

    /**
     * @return array<string, mixed>
     */
    protected function getContentObjectData(): array
    {
        $contentObjectRenderer = $this->request->getAttribute('currentContentObject');
        if ($contentObjectRenderer instanceof ContentObjectRenderer) {
            return $contentObjectRenderer->data;
        }

        return [];
    }
}
