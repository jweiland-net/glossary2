<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/glossary2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Glossary2\Update;

use Doctrine\DBAL\Exception;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\UpgradeWizard;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\Model\RecordState;
use TYPO3\CMS\Core\DataHandling\Model\RecordStateFactory;
use TYPO3\CMS\Core\DataHandling\SlugHelper;
use TYPO3\CMS\Core\Upgrades\DatabaseUpdatedPrerequisite;
use TYPO3\CMS\Core\Upgrades\UpgradeWizardInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Updater to fill empty slug columns of glossary records
 */
#[UpgradeWizard('glossary2UpdateSlug')]
final readonly class GlossarySlugUpdate implements UpgradeWizardInterface
{
    private const TABLE_NAME = 'tx_glossary2_domain_model_glossary';

    private const FIELD_NAME = 'path_segment';

    public function __construct(
        private ConnectionPool $connectionPool,
        private LoggerInterface $logger,
    ) {}

    public function getTitle(): string
    {
        return '[glossary2] Update url slugs of glossary2 records';
    }

    public function getDescription(): string
    {
        return 'Update empty slug column "path_segment" of glossary2 records with an URI compatible version of the title';
    }

    public function updateNecessary(): bool
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE_NAME);
        $amountOfRecordsWithEmptySlug = $queryBuilder
            ->count('*')
            ->from(self::TABLE_NAME)
            ->andWhere(
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->eq(
                        self::FIELD_NAME,
                        $queryBuilder->createNamedParameter('', Connection::PARAM_STR),
                    ),
                    $queryBuilder->expr()->isNull(
                        self::FIELD_NAME,
                    ),
                ),
            )
            ->executeQuery()
            ->fetchOne();

        return (bool)$amountOfRecordsWithEmptySlug;
    }

    /**
     * Performs the accordant updates.
     *
     * @return bool Whether everything went smoothly or not
     * @throws Exception
     */
    public function executeUpdate(): bool
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE_NAME);
        $recordsToUpdate = $queryBuilder
            ->select('*')
            ->from(self::TABLE_NAME)
            ->andWhere(
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->eq(
                        self::FIELD_NAME,
                        $queryBuilder->createNamedParameter('', Connection::PARAM_STR),
                    ),
                    $queryBuilder->expr()->isNull(
                        self::FIELD_NAME,
                    ),
                ),
            )
            ->executeQuery()
            ->fetchAllAssociative();

        $connection = $this->connectionPool->getConnectionForTable(self::TABLE_NAME);
        $slugHelper = $this->getSlugHelper();
        $recordStateFactory = RecordStateFactory::forName(self::TABLE_NAME);
        foreach ($recordsToUpdate as $recordToUpdate) {
            if ((string)$recordToUpdate['title'] === '') {
                $this->logger->notice(
                    'No slug generated for glossary record {uid}, as its title is empty.',
                    ['uid' => (int)$recordToUpdate['uid']],
                );
                continue;
            }

            $pid = (int)$recordToUpdate['pid'];
            $slug = $this->buildUniqueSlug(
                $slugHelper,
                $slugHelper->generate($recordToUpdate, $pid),
                $recordStateFactory->fromArray($recordToUpdate, $pid, (int)$recordToUpdate['uid']),
            );

            $connection->update(
                self::TABLE_NAME,
                [
                    self::FIELD_NAME => $slug,
                ],
                [
                    'uid' => (int)$recordToUpdate['uid'],
                ],
            );
        }

        return true;
    }

    /**
     * Applies the uniqueness configured in "eval" of the TCA slug field, as DataHandler does
     */
    private function buildUniqueSlug(SlugHelper $slugHelper, string $slug, RecordState $state): string
    {
        $evalCodes = GeneralUtility::trimExplode(',', (string)($this->getFieldConfig()['eval'] ?? ''), true);

        return match (true) {
            in_array('uniqueInSite', $evalCodes, true) => $slugHelper->buildSlugForUniqueInSite($slug, $state),
            in_array('uniqueInPid', $evalCodes, true) => $slugHelper->buildSlugForUniqueInPid($slug, $state),
            in_array('unique', $evalCodes, true) => $slugHelper->buildSlugForUniqueInTable($slug, $state),
            default => $slug,
        };
    }

    private function getSlugHelper(): SlugHelper
    {
        return GeneralUtility::makeInstance(
            SlugHelper::class,
            self::TABLE_NAME,
            self::FIELD_NAME,
            $this->getFieldConfig(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getFieldConfig(): array
    {
        return $GLOBALS['TCA'][self::TABLE_NAME]['columns'][self::FIELD_NAME]['config'];
    }

    /**
     * @return string[]
     */
    public function getPrerequisites(): array
    {
        return [
            DatabaseUpdatedPrerequisite::class,
        ];
    }
}
