<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\web\assets\cp;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset as CraftCpAsset;
use craft\web\View;
use Luremo\DataExportBuilder\Plugin;

final class CpAsset extends AssetBundle
{
    /** The texts that cp.js uses. */
    private const MESSAGES = [
        'Add all',
        'Add a field…',
        'As it is',
        'Between several values',
        'Choose',
        'Choose at least one column to see a preview.',
        'Clear all',
        'Column name for {field}',
        'Custom column',
        'Comparison',
        'Date format',
        'Decimals',
        'Field',
        'Field to add to {column}',
        'Move {column}. Use the arrow keys.',
        'No',
        'No field matches your search.',
        'No rows match. Change the filters to see something here.',
        'Not available for this choice of data. The column stays empty.',
        'Remove',
        'Remove {column}',
        'Report rows where this column is empty',
        'Settings for {column}',
        'Text of {column}',
        'These fields do not exist for this choice of data, and stay empty: {fields}',
        'The preview could not be loaded. Try again.',
        'Updating…',
        'Value',
        'Yes',
        'You need the permission to download files to see the rows.',
        '{column} is now column {position} of {total}.',
        '{total, plural, =1{1 row} other{# rows}} in the file.',
        '{total, plural, =1{1 row} other{# rows}} in the file. These are the first {shown}.',
    ];

    public function init(): void
    {
        $this->sourcePath = '@luremo/dataexportbuilder/web/assets/cp/dist';
        $this->depends = [CraftCpAsset::class];
        $this->js = ['cp.js'];
        $this->css = ['cp.css'];

        parent::init();
    }

    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);

        if ($view instanceof View) {
            $view->registerTranslations(Plugin::TRANSLATION_CATEGORY, self::MESSAGES);
        }
    }
}
