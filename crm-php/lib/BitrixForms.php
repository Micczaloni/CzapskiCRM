<?php
declare(strict_types=1);

namespace Crm;

/** Legacy program slugs kept for routing. Public capture is PublicLeadCapture + /forms/widget.js */
final class BitrixForms
{
    private const CDN_BASE = '';

    /** @return list<array{slug:string,formId:string,sec:string,loaderUrl:string,sourceUrl:string}> */
    public static function all(): array
    {
        return [
            self::form('czyste-powietrze', 'demo-1', 'demo', '/clean-air/'),
            self::form('moj-prad', 'demo-2', 'demo', '/solar-grant/'),
            self::form('obrot-energia', 'demo-3', 'demo', '/energy-trade/'),
            self::form('transformacja', 'demo-4', 'demo', '/energy-transition/'),
            self::form('projekty', 'demo-5', 'demo', '/energy-projects/'),
            self::form('oze', 'demo-6', 'demo', '/efficiency/'),
            self::form('hub-wodorowy', 'demo-7', 'demo', '/hydrogen/'),
            self::form('esco', 'demo-8', 'demo', '/esco/'),
            self::form('partnerstwo', 'demo-9', 'demo', '/partnership/'),
            self::form('dotacje', 'demo-10', 'demo', '/grants/'),
            self::form('finansowanie', 'demo-11', 'demo', '/financing/'),
            self::form('audyty', 'demo-12', 'demo', '/audits/'),
            self::form('prawo', 'demo-13', 'demo', '/legal/'),
            self::form('komponenty', 'demo-14', 'demo', '/components/'),
            self::form('ai', 'demo-15', 'demo', '/ai/'),
            self::form('szkolenia', 'demo-16', 'demo', '/training/'),
            self::form('rejestracja-partnera', 'demo-17', 'demo', '/partner-signup/'),
        ];
    }

    /** @return array{slug:string,formId:string,sec:string,loaderUrl:string,sourceUrl:string}|null */
    public static function get(?string $slug): ?array
    {
        if (!$slug) {
            return null;
        }
        foreach (self::all() as $f) {
            if ($f['slug'] === $slug) {
                return $f;
            }
        }
        return null;
    }

    /** @return list<string> */
    public static function slugs(): array
    {
        return array_map(static fn (array $f): string => $f['slug'], self::all());
    }

    public static function b24FormAttr(array $form): string
    {
        return 'inline/' . $form['formId'] . '/' . $form['sec'];
    }

    /** @return array{slug:string,formId:string,sec:string,loaderUrl:string,sourceUrl:string} */
    private static function form(string $slug, string $formId, string $sec, string $path): array
    {
        return [
            'slug' => $slug,
            'formId' => $formId,
            'sec' => $sec,
            'loaderUrl' => self::CDN_BASE === '' ? '' : self::CDN_BASE . '/loader_' . $formId . '.js',
            'sourceUrl' => 'https://partner.example.com' . $path,
        ];
    }
}
