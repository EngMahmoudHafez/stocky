<?php

namespace App\Support;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Admin-written HTML shown to shoppers (store pages). Keeps formatting,
 * links, images and tables; strips scripts, event handlers, iframes and
 * javascript: URLs so a staff account cannot run code in customers' browsers.
 */
final class SafeHtml
{
    private static ?HTMLPurifier $purifier = null;

    public static function clean(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        return self::purifier()->purify($html);
    }

    private static function purifier(): HTMLPurifier
    {
        if (self::$purifier === null) {
            $config = HTMLPurifier_Config::createDefault();
            $config->set('Core.Encoding', 'UTF-8');
            $config->set('Cache.SerializerPath', storage_path('framework/cache'));
            $config->set('HTML.Allowed', 'h1,h2,h3,h4,h5,h6,p[style|dir],div[style|dir],span[style],br,hr,b,strong,i,em,u,s,blockquote,pre,code,ul,ol,li,a[href|title|target|rel],img[src|alt|width|height],table,thead,tbody,tr,th[colspan|rowspan],td[colspan|rowspan]');
            $config->set('CSS.AllowedProperties', 'font-size,font-weight,color,background-color,text-align,text-decoration');
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
            $config->set('Attr.AllowedFrameTargets', ['_blank']);
            self::$purifier = new HTMLPurifier($config);
        }

        return self::$purifier;
    }
}
