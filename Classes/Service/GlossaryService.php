<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/glossary2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Glossary2\Service;

use Doctrine\DBAL\Exception;
use JWeiland\Glossary2\Configuration\ExtConf;
use JWeiland\Glossary2\Event\PostProcessFirstLettersEvent;
use JWeiland\Glossary2\Helper\CharsetHelper;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\Query\Expression\CompositeExpression;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\TypoScript\FrontendTypoScript;
use TYPO3\CMS\Core\TypoScript\TypoScriptService;
use TYPO3\CMS\Core\Utility\ArrayUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\CMS\Core\View\ViewInterface;
use TYPO3\CMS\Extbase\Persistence\Exception\InvalidQueryException;
use TYPO3\CMS\Extbase\Persistence\Generic\Qom\ConstraintInterface;
use TYPO3\CMS\Extbase\Persistence\QueryInterface;
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;

/**
 * Public API to build your glossary (A-Z) for your own Extension
 */
final readonly class GlossaryService
{
    private const DEFAULT_TEMPLATE_PATH = 'EXT:glossary2/Resources/Private/Templates/Glossary.fluid.html';

    /**
     * The constructor must not access the request or any request related
     * configuration. This service is injected into foreign repositories,
     * which are also built in CLI context or functional tests.
     */
    public function __construct(
        private ExtConf $extConf,
        private EventDispatcherInterface $eventDispatcher,
        private ViewFactoryInterface $viewFactory,
        private CharsetHelper $charsetHelper,
        private TypoScriptService $typoScriptService,
        private LoggerInterface $logger,
    ) {}

    /**
     * @template T of object
     * @param QueryBuilder|QueryResultInterface<int, T> $queryBuilder
     * @param array<string, mixed> $options
     * @throws Exception
     */
    public function buildGlossary(
        QueryResultInterface|QueryBuilder $queryBuilder,
        array $options,
        ServerRequestInterface $request,
    ): string {
        $view = $this->getFluidTemplateObject($options, $request);
        $view->assign('glossary', $this->getLinkedGlossary($queryBuilder, $options));
        $view->assign('settings', $options['settings'] ?? []);
        $view->assign('variables', $options['variables'] ?? []);
        $view->assign('options', $options);

        return $view->render();
    }

    /**
     * Creates a constraint which you can use like that:
     * $query = $this->createQuery();
     * $constraints = [];
     * $constraints[] = $glossary2Service->getLetterConstraintForExtbaseQuery($query, 'title', $letter);
     * return $query->matching($query->logicalAnd($constraints))->execute();
     *
     * @template T of object
     * @param QueryInterface<T> $extbaseQuery
     * @throws InvalidQueryException
     */
    public function getLetterConstraintForExtbaseQuery(
        QueryInterface $extbaseQuery,
        string $column,
        string $letter,
    ): ConstraintInterface {
        $letterConstraints = [];
        if ($letter === '0-9') {
            for ($i = 0; $i < 10; $i++) {
                $letterConstraints[] = $extbaseQuery->like($column, $i . '%');
            }
        } else {
            $letterConstraints[] = $extbaseQuery->like(
                $column,
                addcslashes($letter, '_%') . '%',
            );
        }

        return $extbaseQuery->logicalOr(...$letterConstraints);
    }

    /**
     * Creates an expression which you can use like that:
     *
     * $queryBuilder = $connectionPool->getQueryBuilderForTable('my_table');
     * $queryBuilder->andWhere($glossary2Service->getLetterConstraintForDoctrineQuery($queryBuilder, 'title', $letter));
     */
    public function getLetterConstraintForDoctrineQuery(
        QueryBuilder $queryBuilder,
        string $column,
        string $letter,
    ): CompositeExpression {
        $letterConstraints = [];
        if ($letter === '0-9') {
            for ($i = 0; $i < 10; $i++) {
                $letterConstraints[] = $queryBuilder->expr()->like(
                    $column,
                    $queryBuilder->createNamedParameter($i . '%'),
                );
            }
        } else {
            $letterConstraints[] = $queryBuilder->expr()->like(
                $column,
                $queryBuilder->createNamedParameter(
                    $queryBuilder->escapeLikeWildcards($letter) . '%',
                ),
            );
        }

        return $queryBuilder->expr()->or(...$letterConstraints);
    }

    /**
     * @template T of object
     * @param QueryBuilder|QueryResultInterface<int, T> $queryBuilder
     * @param array<string, mixed> $options
     * @return array<int, array<string, bool|string>>
     * @throws Exception
     */
    private function getLinkedGlossary(QueryResultInterface|QueryBuilder $queryBuilder, array $options): array
    {
        // These are the available first letters from Database
        $availableLetters = $this->getAvailableLetters($queryBuilder, $options);

        // These are the configured first letters which are allowed to be visible in frontend by TS configuration
        $possibleLetters = GeneralUtility::trimExplode(
            ',',
            $options['possibleLetters'] ?? $this->extConf->getPossibleLetters(),
            true,
        );

        // Mark letter as link (true) or not-linked (false)
        $glossaryLetterHasEntries = [];
        foreach ($possibleLetters as $possibleLetter) {
            $glossaryLetterHasEntries[] = [
                'letter' => $possibleLetter,
                'hasLink' => in_array($possibleLetter, $availableLetters, true),
                'isRequestedLetter' => ($options['variables']['letter'] ?? '') === $possibleLetter,
            ];
        }

        return $glossaryLetterHasEntries;
    }

    /**
     * @template T of object
     * @param QueryBuilder|QueryResultInterface<int, T> $queryBuilder
     * @param array<string, mixed> $options
     * @return array<int, string>
     * @throws Exception
     */
    private function getAvailableLetters(QueryResultInterface|QueryBuilder $queryBuilder, array $options): array
    {
        $mergeNumbers = (bool)($options['mergeNumbers'] ?? true);

        // These are the available first letters from Database
        $availableChars = $this->getFirstLettersOfGlossaryRecords(
            $queryBuilder,
            $options['column'] ?? 'title',
            $options['columnAlias'] ?? 'Letter',
        );

        $availableNumbers = array_filter($availableChars, is_numeric(...));

        $availableLetters = array_diff($availableChars, $availableNumbers);

        // If merge is activated, merge all numbers to 0-9
        if ($mergeNumbers && $availableNumbers !== []) {
            $availableNumbers = ['0-9'];
        }

        return array_merge($availableNumbers, $availableLetters);
    }

    /**
     * @template T of object
     * @param QueryBuilder|QueryResultInterface<int, T> $queryBuilder
     * @return array<int, string>
     * @throws Exception
     */
    private function getFirstLettersOfGlossaryRecords(
        QueryResultInterface|QueryBuilder $queryBuilder,
        string $column,
        string $columnAlias,
    ): array {
        $firstLetters = $queryBuilder instanceof QueryResultInterface
            ? $this->getFirstLettersFromQueryResult($queryBuilder, $column)
            : $this->getFirstLettersFromQueryBuilder($queryBuilder, $column, $columnAlias);

        $firstLetters = $this->cleanUpFirstLetters($firstLetters);

        /** @var PostProcessFirstLettersEvent $event */
        $event = $this->eventDispatcher->dispatch(new PostProcessFirstLettersEvent($firstLetters));

        return $event->getFirstLetters();
    }

    /**
     * The SELECT part of an Extbase query can not be modified, so all
     * records have to be iterated to collect their first letters.
     *
     * @template T of object
     * @param QueryResultInterface<int, T> $queryResult
     * @return array<string, string>
     */
    private function getFirstLettersFromQueryResult(QueryResultInterface $queryResult, string $column): array
    {
        $firstLetters = [];
        $propertyGetter = 'get' . GeneralUtility::underscoredToUpperCamelCase($column);
        foreach ($queryResult as $record) {
            if (method_exists($record, $propertyGetter)) {
                $firstLetter = mb_strtolower(mb_substr((string)$record->$propertyGetter(), 0, 1));
                $firstLetters[$firstLetter] = $firstLetter;
            }
        }

        return $firstLetters;
    }

    /**
     * Selects the distinct first characters of the column. The substring
     * expression of the database platform is character based, so
     * multibyte first letters like "Ä" are returned completely.
     *
     * @return array<string, string>
     * @throws Exception
     */
    private function getFirstLettersFromQueryBuilder(
        QueryBuilder $queryBuilder,
        string $column,
        string $columnAlias,
    ): array {
        $substringExpression = $queryBuilder->getConnection()->getDatabasePlatform()->getSubstringExpression(
            $queryBuilder->quoteIdentifier($column),
            '1',
            '1',
        );

        $queryResult = $queryBuilder
            ->selectLiteral($substringExpression . ' AS ' . $queryBuilder->quoteIdentifier($columnAlias))
            ->groupBy($columnAlias)
            ->orderBy($columnAlias)
            ->executeQuery();

        $firstLetters = [];
        while ($record = $queryResult->fetchAssociative()) {
            $firstLetter = mb_strtolower((string)$record[$columnAlias]);
            $firstLetters[$firstLetter] = $firstLetter;
        }

        return $firstLetters;
    }

    /**
     * GROUP BY of DB will group all "a" letters like a, á, â, à to ONE of them. If grouped letter
     * is "a", everything is fine, but in case of "á" we have to convert this letter to ASCII "a" representation.
     * As a special char may be converted into multiple ASCII chars (ä => ae), only the first char is used.
     *
     * @param array<string, string> $firstLetters
     * @return array<int, string>
     */
    private function cleanUpFirstLetters(array $firstLetters): array
    {
        $cleanedFirstLetters = [];
        foreach ($firstLetters as $firstLetter) {
            // Map special chars like Ä => a
            $cleanedFirstLetter = mb_substr($this->charsetHelper->sanitize($firstLetter), 0, 1);

            // Skip all chars which are not numbers or letters. Maybe spaces, tabs, - or others
            if (preg_match('~^[[:alnum:]]$~', $cleanedFirstLetter)) {
                $cleanedFirstLetters[] = $cleanedFirstLetter;
            }
        }

        // Sort and remove duplicate letters
        sort($cleanedFirstLetters);

        return array_values(array_unique($cleanedFirstLetters));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function getFluidTemplateObject(array $options, ServerRequestInterface $request): ViewInterface
    {
        $viewFactoryData = new ViewFactoryData(
            templatePathAndFilename: $this->getTemplatePath($options, $request),
            request: $request,
        );

        return $this->viewFactory->create($viewFactoryData);
    }

    /**
     * Returns the absolute path of the first configured template which is allowed and exists.
     * Paths which are not usable are skipped, so the glossary never renders a non-existing path.
     *
     * @param array<string, mixed> $options
     */
    private function getTemplatePath(array $options, ServerRequestInterface $request): string
    {
        $templatePathCandidates = $this->getTemplatePathCandidates($options, $request);
        foreach ($templatePathCandidates as $templatePath) {
            $absoluteTemplatePath = GeneralUtility::getFileAbsFileName($templatePath);
            if ($absoluteTemplatePath !== '' && is_file($absoluteTemplatePath)) {
                return $absoluteTemplatePath;
            }
        }

        if ($templatePathCandidates !== []) {
            $this->logger->info(
                'None of the configured template paths of glossary2 exists or is allowed. Using default template.',
                ['templatePaths' => $templatePathCandidates],
            );
        }

        return GeneralUtility::getFileAbsFileName(self::DEFAULT_TEMPLATE_PATH);
    }

    /**
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private function getTemplatePathCandidates(array $options, ServerRequestInterface $request): array
    {
        $candidates = [
            // Priority 1. Use path from site settings of glossary2
            $this->getTemplatePathFromSiteSettings($request),
            // Priority 2 and 3. Use path from TypoScript of glossary2
            ...$this->getTemplatePathsFromTypoScript($options, $request),
            // Priority 4. Use path of foreign extension
            is_string($options['templatePath'] ?? null) ? trim($options['templatePath']) : '',
            // Priority 5. Use path from ExtConf of glossary2
            $this->extConf->getTemplatePath(),
        ];

        return array_values(array_unique(array_filter($candidates, static fn(string $path): bool => $path !== '')));
    }

    private function getTemplatePathFromSiteSettings(ServerRequestInterface $request): string
    {
        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            return '';
        }

        $siteSettings = $site->getSettings();
        if (!$siteSettings->has('glossary2.templatePath')) {
            return '';
        }

        return trim((string)$siteSettings->get('glossary2.templatePath'));
    }

    /**
     * Priority 2. Use extKey individual path from TypoScript of glossary2
     * plugin.tx_glossary2.settings.templatePath.default = EXT:site_package/.../Glossary2.html
     * plugin.tx_glossary2.settings.templatePath.clubdirectory = EXT:site_package/.../Club.html
     *
     * Priority 3. Use path from TypoScript of glossary2
     * plugin.tx_glossary2.settings.templatePath = EXT:site_package/.../Glossary2.html
     *
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private function getTemplatePathsFromTypoScript(array $options, ServerRequestInterface $request): array
    {
        $templatePath = $this->getGlossary2Settings($request)['templatePath'] ?? '';
        if (is_string($templatePath)) {
            return [trim($templatePath)];
        }

        if (!is_array($templatePath)) {
            return [];
        }

        $extKey = GeneralUtility::camelCaseToLowerCaseUnderscored((string)($options['extensionName'] ?? 'glossary2'));

        return [
            is_string($templatePath[$extKey] ?? null) ? trim($templatePath[$extKey]) : '',
            is_string($templatePath['default'] ?? null) ? trim($templatePath['default']) : '',
        ];
    }

    /**
     * Returns the settings of plugin.tx_glossary2.settings merged with
     * plugin.tx_glossary2_glossary.settings from the frontend TypoScript of
     * the given request. These are the settings of glossary2 and NOT of the
     * calling extension which uses this API.
     *
     * @return array<string, mixed>
     */
    private function getGlossary2Settings(ServerRequestInterface $request): array
    {
        $frontendTypoScript = $request->getAttribute('frontend.typoscript');
        if (!$frontendTypoScript instanceof FrontendTypoScript) {
            $this->logger->warning(
                'The request does not contain frontend TypoScript. TypoScript settings of glossary2 are ignored.',
            );

            return [];
        }

        try {
            $pluginSetup = $frontendTypoScript->getSetupArray()['plugin.'] ?? [];
        } catch (\RuntimeException) {
            // The setup array is not initialized in cached frontend scope
            $this->logger->warning(
                'The TypoScript setup of the request is not initialized. TypoScript settings of glossary2 are ignored.',
            );

            return [];
        }

        if (!isset($pluginSetup['tx_glossary2.']['settings.'])) {
            $this->logger->warning(
                'TypoScript plugin.tx_glossary2.settings not found. Missing static template or site set of glossary2?',
            );
        }

        $settings = $this->typoScriptService->convertTypoScriptArrayToPlainArray(
            $pluginSetup['tx_glossary2.']['settings.'] ?? [],
        );
        ArrayUtility::mergeRecursiveWithOverrule(
            $settings,
            $this->typoScriptService->convertTypoScriptArrayToPlainArray(
                $pluginSetup['tx_glossary2_glossary.']['settings.'] ?? [],
            ),
        );

        return $settings;
    }
}
