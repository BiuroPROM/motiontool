<?php

declare(strict_types=1);

namespace app\plugins\prom;

use yii\web\AssetBundle;

/** Fonts, look, logo and icon of PROM, after the website prom.info.pl. The images are SVG files with the original PNGs inside. */
class Assets extends AssetBundle
{
    public $sourcePath = '@app/plugins/prom/assets/';

    public $css = ['prom.css'];

    public static function url(string $file): string
    {
        $manager = \Yii::$app->getAssetManager();
        return $manager->getAssetUrl($manager->getBundle(self::class), $file);
    }
}
