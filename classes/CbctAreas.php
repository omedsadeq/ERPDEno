<?php
require_once __DIR__ . '/Settings.php';

/**
 * CBCT by area — ناوچەکانی CBCT
 *
 * The X-ray machine takes a CBCT of one of five areas, never of «tooth 6».
 * With the switch Settings::XRAY_CBCT_AREAS on, the request form offers those
 * five, as the machine's own screen does, with the jaw beside them:
 *
 *   Left Molar 6-7-8 | Left 4-5 | Incisor 1-2-3 (both sides) | Right 4-5 | Right Molar 6-7-8
 *
 * A request keeps the choice in xray_requests.cbct_jaw / cbct_areas. The same
 * choice is also written as text in determine_details and as the teeth it
 * covers in selected_teeth / determine_teeth, so every page that knows only
 * those older columns still says something true. A request made before (or
 * with the switch off) has no areas and is shown by its teeth, as always.
 *
 * The X-ray department chooses three things about it for itself, on
 * xray/cbct-options.php: which side is drawn first (ordered), whether the jaw
 * is asked (asksJaw; a request made without it keeps cbct_jaw NULL), and
 * whether the segment and its price follow the number of areas (pricesByAreas).
 */
class CbctAreas
{
    /** In the order of the form's own tooth chart: left side of the page first. Draw them with ordered(). */
    public const AREAS = [
        'left_molar'  => ['en' => 'Left Molar',  'ku' => 'چەپی دواوە',  'sides' => ['left'],          'numbers' => [6, 7, 8]],
        'left'        => ['en' => 'Left',        'ku' => 'چەپ',         'sides' => ['left'],          'numbers' => [4, 5]],
        'incisor'     => ['en' => 'Incisor',     'ku' => 'پێشەوە',      'sides' => ['left', 'right'], 'numbers' => [1, 2, 3]],
        'right'       => ['en' => 'Right',       'ku' => 'ڕاست',        'sides' => ['right'],         'numbers' => [4, 5]],
        'right_molar' => ['en' => 'Right Molar', 'ku' => 'ڕاستی دواوە', 'sides' => ['right'],         'numbers' => [6, 7, 8]],
    ];

    public const JAWS = [
        'both'  => ['en' => 'Upper + Lower', 'ku' => 'سەرەوە و خوارەوە'],
        'upper' => ['en' => 'Upper',         'ku' => 'سەرەوە'],
        'lower' => ['en' => 'Lower',         'ku' => 'خوارەوە'],
    ];

    /** FDI quadrant of each side of each jaw. */
    private const QUADRANTS = ['upper' => ['right' => 1, 'left' => 2], 'lower' => ['left' => 3, 'right' => 4]];

    /** AREAS as this clinic's machine shows them, first one at the left of the row. */
    public static function ordered(): array
    {
        return Settings::cbctChoice(Settings::XRAY_CBCT_ORDER) === 'right' ? array_reverse(self::AREAS, true) : self::AREAS;
    }

    public static function asksJaw(): bool
    {
        return Settings::cbctChoice(Settings::XRAY_CBCT_JAW) === 'ask';
    }

    public static function pricesByAreas(): bool
    {
        return Settings::cbctChoice(Settings::XRAY_CBCT_PRICE) === 'areas';
    }

    /**
     * The XRAY_CBCT_SCOPES key a number of areas is priced as: one area = one
     * segment, two = two, three or more = the full mouth. Upper and lower of
     * the same area count once. xray/request.php has the same rule in script.
     */
    public static function segment(int $areas): string
    {
        return $areas >= 3 ? 'full' : ($areas === 2 ? '2seg' : '1seg');
    }

    /**
     * What was posted (or stored) → a clean choice, or null when no area was
     * chosen. Unknown names are dropped and the order is always AREAS' own.
     * A null jaw means it was not asked; an unknown one means both.
     *
     * @param array|string|null $areas
     * @return array{jaw:?string,areas:string[]}|null
     */
    public static function clean($jaw, $areas): ?array
    {
        $asked = is_array($areas) ? $areas : explode(',', (string)$areas);
        $asked = array_map(static function ($a) { return is_scalar($a) ? trim((string)$a) : ''; }, $asked);
        $kept = array_values(array_intersect(array_keys(self::AREAS), $asked));
        if (!$kept) {
            return null;
        }
        if ($jaw !== null) {
            $jaw = is_string($jaw) && isset(self::JAWS[$jaw]) ? $jaw : 'both';
        }
        return ['jaw' => $jaw, 'areas' => $kept];
    }

    /** The choice kept on a request row; null for any other request. */
    public static function ofRequest(array $request): ?array
    {
        if (($request['xray_type'] ?? '') !== 'cbct' || empty($request['cbct_areas'])) {
            return null;
        }
        return self::clean($request['cbct_jaw'] ?? null, $request['cbct_areas']);
    }

    /** The teeth the choice covers, as FDI numbers. */
    public static function teeth(array $choice): array
    {
        $jaws = in_array($choice['jaw'], [null, 'both'], true) ? ['upper', 'lower'] : [$choice['jaw']];
        $teeth = [];
        foreach ($jaws as $jaw) {
            foreach ($choice['areas'] as $area) {
                foreach (self::AREAS[$area]['sides'] as $side) {
                    foreach (self::AREAS[$area]['numbers'] as $n) {
                        $teeth[] = self::QUADRANTS[$jaw][$side] * 10 + $n;
                    }
                }
            }
        }
        sort($teeth);
        return $teeth;
    }

    /** «Incisor, Right Molar — Upper», as the machine names them; no jaw when it was not asked. */
    public static function text(array $choice): string
    {
        $names = array_map(static function ($a) { return self::AREAS[$a]['en']; }, $choice['areas']);
        return implode(', ', $names) . ($choice['jaw'] === null ? '' : ' — ' . self::JAWS[$choice['jaw']]['en']);
    }

    /** The columns a new request stores for the choice. */
    public static function columns(array $choice): array
    {
        $teeth = implode(',', self::teeth($choice));
        return [
            'cbct_jaw'          => $choice['jaw'],
            'cbct_areas'        => implode(',', $choice['areas']),
            'full_mouth'        => 0,
            'determine_details' => self::text($choice),
            'selected_teeth'    => $teeth,
            'determine_teeth'   => $teeth,
        ];
    }

    /**
     * The five areas for upper and lower, the chosen ones filled (one row
     * without a jaw when it was not asked). A plain table with inline styles: the same markup is used on the request page,
     * on the printed sheet and by mPDF. Always left-to-right, so a Kurdish
     * page can never swap the two sides.
     */
    public static function html(array $choice): string
    {
        $cell = 'border:1px solid #333;text-align:center;padding:4px 3px;font-size:10px;line-height:1.25;';
        $out = '<table dir="ltr" class="cbct-areas" style="border-collapse:collapse;width:100%;direction:ltr;table-layout:fixed;">';
        foreach ($choice['jaw'] === null ? [null] : ['upper', 'lower'] as $jaw) {
            $out .= '<tr>' . ($jaw === null ? '' : '<td class="cbct-jaw-name" style="' . $cell . 'width:15%;border:0;font-weight:bold;">' . self::JAWS[$jaw]['en'] . '</td>');
            foreach (self::ordered() as $key => $area) {
                $on = in_array($choice['jaw'], ['both', $jaw], true) && in_array($key, $choice['areas'], true);
                // the tick is there for a black-and-white print and for eyes that miss the fill
                $out .= '<td class="' . ($on ? 'is-on' : 'is-off') . '" style="' . $cell
                    . ($on ? 'background-color:#d9d9d9;font-weight:bold;color:#000;' : 'color:#999;') . '">'
                    . ($on ? '&#10003; ' : '') . $area['en'] . '</td>';
            }
            $out .= '</tr>';
        }
        return $out . '</table>';
    }
}
