<?php

declare(strict_types=1);

// The unit tests use Craft's classes, but no running Craft application.
$vendorPath = getenv('CRAFT_VENDOR_PATH') ?: dirname(__DIR__) . '/vendor';

require $vendorPath . '/autoload.php';
require $vendorPath . '/yiisoft/yii2/Yii.php';
require $vendorPath . '/craftcms/cms/src/Craft.php';
