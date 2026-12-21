<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/glossary2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Extbase\Utility\ExtensionUtility;

$pluginSignature = ExtensionUtility::registerPlugin(
    'glossary2',
    'Glossary',
    'glossary2.db:plugin.glossary.title',
    'ext-glossary2-wizard-icon',
    'plugins',
    'glossary2.db:plugin.glossary.description',
    'FILE:EXT:glossary2/Configuration/FlexForms/Glossary.xml',
);

// The plugin type is based on the "header" type, which does not contain the record storage page
ExtensionManagementUtility::addToAllTCAtypes(
    'tt_content',
    'pages, recursive',
    $pluginSignature,
    'after:pi_flexform',
);
