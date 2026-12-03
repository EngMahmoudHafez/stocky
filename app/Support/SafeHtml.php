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
            // What the store-page editor (Quill 2, RichTextEditor.vue) produces:
            // headings, bold/italic/underline/strike, lists, colours, alignment
            // (ql-align-* classes), links and images (often data: URIs).
            $config->set('HTML.Allowed', 'h1[class],h2[class],h3[class],h4[class],h5[class],h6[class],p[style|dir|class],div[style|dir|class],span[style|class],br,hr,b,strong,i,em,u,s,blockquote[class],pre,code,ol[class],ul[class],li[class|data-list],a[href|title|target|rel],img[src|alt|width|height],table,thead,tbody,tr,th[colspan|rowspan],td[colspan|rowspan]');
            $config->set('Attr.AllowedClasses', [
                'ql-align-center', 'ql-align-right', 'ql-align-justify', 'ql-direction-rtl', 'ql-ui',
                'ql-indent-1', 'ql-indent-2', 'ql-indent-3', 'ql-indent-4', 'ql-indent-5', 'ql-indent-6', 'ql-indent-7', 'ql-indent-8',
            ]);
            $config->set('CSS.AllowedProperties', 'font-size,font-weight,color,background-color,text-align,text-decoration');
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true, 'data' => true]);
            $config->set('Attr.AllowedFrameTargets', ['_blank']);
            $config->set('Attr.DefaultImageAlt', '');
            $config->set('HTML.DefinitionID', 'stocky-store-pages');
            $config->set('HTML.DefinitionRev', 1);
            if ($def = $config->maybeGetRawHTMLDefinition()) {
                // Quill 2 marks bullet vs numbered items on <li data-list>.
                $def->addAttribute('li', 'data-list', 'Enum#ordered,bullet,checked,unchecked');
            }
            self::$purifier = new HTMLPurifier($config);
        }

        return self::$purifier;
    }
}
