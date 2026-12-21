<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Chart\Donut;

final class DonutTest extends TestCase
{
    /**
     * Data used by the embedded legacy geometry oracle (see below).
     *
     * @var list<array{label: string, value: float}>
     */
    private const ORACLE_DATA = [
        ['label' => 'a', 'value' => 1],
        ['label' => 'b', 'value' => 1],
        ['label' => 'c', 'value' => 1],
    ];

    /**
     * ANSI-stripped render of `Donut::mocha(ORACLE_DATA)->withSize(21)` captured
     * from the pre-aspect code at e2d17a4c9 (md5 924a4b13d91af2e8987cd83009323511).
     * Base64-chunked so trailing row padding survives any whitespace linting.
     */
    private const LEGACY_FILLED_21 =
        'ICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICDiloggICAgICAgICAgCiAgICAgIOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKW'
        . 'iOKWiCAgICAgIAogICAgIOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiCAgICAgCiAgICDilojilojilojilojiloji'
        . 'lojilojilojilojilojilojilojiloggICAgCiAgIOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKW'
        . 'iCAgIAogIOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiCAgCiAg4paI4paI4paI4paI'
        . '4paI4paIICAgICDilojilojilojilojilojiloggIAogIOKWiOKWiOKWiOKWiOKWiCAgICAgICDilojilojilojilojiloggIAog'
        . 'IOKWiOKWiOKWiOKWiOKWiCAgICAgICDilojilojilojilojiloggIAog4paI4paI4paI4paI4paI4paIICAgICAgIOKWiOKWiOKW'
        . 'iOKWiOKWiOKWiCAKICDilojilojilojilojiloggICAgICAg4paI4paI4paI4paI4paIICAKICDilojilojilojilojiloggICAg'
        . 'ICAg4paI4paI4paI4paI4paIICAKICDilojilojilojilojilojiloggICAgIOKWiOKWiOKWiOKWiOKWiOKWiCAgCiAg4paI4paI'
        . '4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paIICAKICAg4paI4paI4paI4paI4paI4paI4paI4paI'
        . '4paI4paI4paI4paI4paI4paI4paIICAgCiAgICDilojilojilojilojilojilojilojilojilojilojilojilojiloggICAgCiAg'
        . 'ICAg4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paIICAgICAKICAgICAg4paI4paI4paI4paI4paI4paI4paI4paI4paI'
        . 'ICAgICAgCiAgICAgICAgICDiloggICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgIA==';

    /**
     * Same capture for the empty placeholder ring,
     * `Donut::new([])->withSize(21)` (md5 9fd29b25bdd5ca978d1b51c9cafa2152).
     */
    private const LEGACY_EMPTY_21 =
        'ICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICDilpEgICAgICAgICAgCiAgICAgIOKWkeKWkeKWkeKWkeKWkeKWkeKWkeKW'
        . 'keKWkSAgICAgIAogICAgIOKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkSAgICAgCiAgICDilpHilpHilpHilpHilpHi'
        . 'lpHilpHilpHilpHilpHilpHilpHilpEgICAgCiAgIOKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKW'
        . 'kSAgIAogIOKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkSAgCiAg4paR4paR4paR4paR'
        . '4paR4paRICAgICDilpHilpHilpHilpHilpHilpEgIAogIOKWkeKWkeKWkeKWkeKWkSAgICAgICDilpHilpHilpHilpHilpEgIAog'
        . 'IOKWkeKWkeKWkeKWkeKWkSAgICAgICDilpHilpHilpHilpHilpEgIAog4paR4paR4paR4paR4paR4paRICAgICAgIOKWkeKWkeKW'
        . 'keKWkeKWkeKWkSAKICDilpHilpHilpHilpHilpEgICAgICAg4paR4paR4paR4paR4paRICAKICDilpHilpHilpHilpHilpEgICAg'
        . 'ICAg4paR4paR4paR4paR4paRICAKICDilpHilpHilpHilpHilpHilpEgICAgIOKWkeKWkeKWkeKWkeKWkeKWkSAgCiAg4paR4paR'
        . '4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paRICAKICAg4paR4paR4paR4paR4paR4paR4paR4paR'
        . '4paR4paR4paR4paR4paR4paR4paRICAgCiAgICDilpHilpHilpHilpHilpHilpHilpHilpHilpHilpHilpHilpHilpEgICAgCiAg'
        . 'ICAg4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paRICAgICAKICAgICAg4paR4paR4paR4paR4paR4paR4paR4paR4paR'
        . 'ICAgICAgCiAgICAgICAgICDilpEgICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgIA==';

    /**
     * The 14 declared quadrant/block-drawing runes of the smooth rim
     * (chart_plan.md S5): singles ▘▝▖▗, orthogonal halves ▀▄▌▐, diagonals
     * ▚▞, three-of-four ▛▜▙▟ — everything withSmoothRim() may emit besides
     * the full block █ and the blank space.
     */
    private const QUADRANT_RUNES = ['▘', '▝', '▖', '▗', '▀', '▄', '▌', '▐', '▚', '▞', '▛', '▜', '▙', '▟'];

    /**
     * ANSI-stripped render of `Donut::mocha(ORACLE_DATA)->withSize(21)` captured
     * from the committed post-S4 code (md5 954349b37da821c364643777e4dda425),
     * the default flag-off oracle for S5: the smooth-rim feature must not move
     * a single byte of legacy output. Base64-chunked per the S4 style so
     * trailing row padding survives whitespace linting.
     */
    private const PRE_S5_DEFAULT_FILLED_21 =
        'ICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAKICAgICAgICAg'
        . 'ICAgICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAKICAgICAg4paI4paI4paI4paI'
        . '4paI4paI4paI4paI4paIICAgICAgCiAgICDilojilojilojilojilojilojilojilojilojilojilojilojiloggICAgCiAg4paI'
        . '4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paIICAKICDilojilojilojilojiloggICAgICAg'
        . '4paI4paI4paI4paI4paIICAKIOKWiOKWiOKWiOKWiOKWiOKWiCAgICAgICDilojilojilojilojilojiloggCiAg4paI4paI4paI'
        . '4paI4paIICAgICAgIOKWiOKWiOKWiOKWiOKWiCAgCiAg4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI4paI'
        . '4paI4paI4paIICAKICAgIOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiOKWiCAgICAKICAgICAg4paI4paI4paI'
        . '4paI4paI4paI4paI4paI4paIICAgICAgCiAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAKICAgICAg'
        . 'ICAgICAgICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAKICAgICAgICAgICAgICAg'
        . 'ICAgICAg';

    /**
     * Same capture for the empty placeholder ring,
     * `Donut::new([])->withSize(21)` (md5 f356949319ea0269bf4e8c801da6c74a);
     * renderEmpty() is not touched by the smooth rim at all.
     */
    private const PRE_S5_DEFAULT_EMPTY_21 =
        'ICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAKICAgICAgICAg'
        . 'ICAgICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAKICAgICAg4paR4paR4paR4paR'
        . '4paR4paR4paR4paR4paRICAgICAgCiAgICDilpHilpHilpHilpHilpHilpHilpHilpHilpHilpHilpHilpHilpEgICAgCiAg4paR'
        . '4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paRICAKICDilpHilpHilpHilpHilpEgICAgICAg'
        . '4paR4paR4paR4paR4paRICAKIOKWkeKWkeKWkeKWkeKWkeKWkSAgICAgICDilpHilpHilpHilpHilpHilpEgCiAg4paR4paR4paR'
        . '4paR4paRICAgICAgIOKWkeKWkeKWkeKWkeKWkSAgCiAg4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR'
        . '4paR4paR4paRICAKICAgIOKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkSAgICAKICAgICAg4paR4paR4paR'
        . '4paR4paR4paR4paR4paR4paRICAgICAgCiAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAKICAgICAg'
        . 'ICAgICAgICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAKICAgICAgICAgICAgICAg'
        . 'ICAgICAg';

    /**
     * RAW render (SGR escapes included — S6 rewrites the SGR emission path, so
     * an ANSI-stripped oracle would not pin it) of
     * `Donut::mocha(ORACLE_DATA)->withSize(21)` captured from the committed
     * post-S5 code at f14fefece, recaptured at sugar-charts-STEP-115 (md5 21261ba70014e53d2e3fd1aacd52923c), the
     * default-fill oracle for S6: the fill style must not move a single byte of
     * legacy output. Recaptured because backgroundColor became a live paint
     * pass in STEP-115 — the field the ring sits on now carries its SGR.
     * Base64-chunked per the S4/S5 style.
     */
    private const PRE_S6_RAW_FILLED_21 =
        'G1s0ODsyOzQ5OzUwOzY4bSAgICAgICAgICAgICAgICAgICAgIBtbMG0KG1s0ODsyOzQ5OzUwOzY4'
         . 'bSAgICAgICAgICAgICAgICAgICAgIBtbMG0KG1s0ODsyOzQ5OzUwOzY4bSAgICAgICAgICAgICAg'
         . 'ICAgICAgIBtbMG0KG1s0ODsyOzQ5OzUwOzY4bSAgICAgICAgICAgICAgICAgICAgIBtbMG0KG1s0'
         . 'ODsyOzQ5OzUwOzY4bSAgICAgICAgICAgICAgICAgICAgIBtbMG0KG1s0ODsyOzQ5OzUwOzY4bSAg'
         . 'ICAgICAgICAgICAgICAgICAgIBtbMG0KG1s0ODsyOzQ5OzUwOzY4bSAgICAgIBtbMG0bWzM4OzI7'
         . 'MTM3OzE4MDsyNTBt4paIG1swbRtbMzg7MjsxMzc7MTgwOzI1MG3ilogbWzBtG1szODsyOzEzNzsx'
         . 'ODA7MjUwbeKWiBtbMG0bWzM4OzI7MTM3OzE4MDsyNTBt4paIG1swbRtbMzg7MjsxMzc7MTgwOzI1'
         . 'MG3ilogbWzBtG1szODsyOzEzNzsxODA7MjUwbeKWiBtbMG0bWzM4OzI7MTM3OzE4MDsyNTBt4paI'
         . 'G1swbRtbMzg7MjsxMzc7MTgwOzI1MG3ilogbWzBtG1szODsyOzEzNzsxODA7MjUwbeKWiBtbMG0b'
         . 'WzQ4OzI7NDk7NTA7NjhtICAgICAgG1swbQobWzQ4OzI7NDk7NTA7NjhtICAgIBtbMG0bWzM4OzI7'
         . 'MTY2OzIyNzsxNjFt4paIG1swbRtbMzg7MjsxNjY7MjI3OzE2MW3ilogbWzBtG1szODsyOzE2Njsy'
         . 'Mjc7MTYxbeKWiBtbMG0bWzM4OzI7MTM3OzE4MDsyNTBt4paIG1swbRtbMzg7MjsxMzc7MTgwOzI1'
         . 'MG3ilogbWzBtG1szODsyOzEzNzsxODA7MjUwbeKWiBtbMG0bWzM4OzI7MTM3OzE4MDsyNTBt4paI'
         . 'G1swbRtbMzg7MjsxMzc7MTgwOzI1MG3ilogbWzBtG1szODsyOzEzNzsxODA7MjUwbeKWiBtbMG0b'
         . 'WzM4OzI7MTM3OzE4MDsyNTBt4paIG1swbRtbMzg7MjsxMzc7MTgwOzI1MG3ilogbWzBtG1szODsy'
         . 'OzEzNzsxODA7MjUwbeKWiBtbMG0bWzM4OzI7MTM3OzE4MDsyNTBt4paIG1swbRtbNDg7Mjs0OTs1'
         . 'MDs2OG0gICAgG1swbQobWzQ4OzI7NDk7NTA7NjhtICAbWzBtG1szODsyOzE2NjsyMjc7MTYxbeKW'
         . 'iBtbMG0bWzM4OzI7MTY2OzIyNzsxNjFt4paIG1swbRtbMzg7MjsxNjY7MjI3OzE2MW3ilogbWzBt'
         . 'G1szODsyOzE2NjsyMjc7MTYxbeKWiBtbMG0bWzM4OzI7MTY2OzIyNzsxNjFt4paIG1swbRtbMzg7'
         . 'MjsxNjY7MjI3OzE2MW3ilogbWzBtG1szODsyOzEzNzsxODA7MjUwbeKWiBtbMG0bWzM4OzI7MTM3'
         . 'OzE4MDsyNTBt4paIG1swbRtbMzg7MjsxMzc7MTgwOzI1MG3ilogbWzBtG1szODsyOzEzNzsxODA7'
         . 'MjUwbeKWiBtbMG0bWzM4OzI7MTM3OzE4MDsyNTBt4paIG1swbRtbMzg7MjsxMzc7MTgwOzI1MG3i'
         . 'logbWzBtG1szODsyOzEzNzsxODA7MjUwbeKWiBtbMG0bWzM4OzI7MTM3OzE4MDsyNTBt4paIG1sw'
         . 'bRtbMzg7MjsxMzc7MTgwOzI1MG3ilogbWzBtG1szODsyOzEzNzsxODA7MjUwbeKWiBtbMG0bWzM4'
         . 'OzI7MTM3OzE4MDsyNTBt4paIG1swbRtbNDg7Mjs0OTs1MDs2OG0gIBtbMG0KG1s0ODsyOzQ5OzUw'
         . 'OzY4bSAgG1swbRtbMzg7MjsxNjY7MjI3OzE2MW3ilogbWzBtG1szODsyOzE2NjsyMjc7MTYxbeKW'
         . 'iBtbMG0bWzM4OzI7MTY2OzIyNzsxNjFt4paIG1swbRtbMzg7MjsxNjY7MjI3OzE2MW3ilogbWzBt'
         . 'G1szODsyOzE2NjsyMjc7MTYxbeKWiBtbMG0bWzQ4OzI7NDk7NTA7NjhtICAgICAgIBtbMG0bWzM4'
         . 'OzI7MTM3OzE4MDsyNTBt4paIG1swbRtbMzg7MjsxMzc7MTgwOzI1MG3ilogbWzBtG1szODsyOzEz'
         . 'NzsxODA7MjUwbeKWiBtbMG0bWzM4OzI7MTM3OzE4MDsyNTBt4paIG1swbRtbMzg7MjsxMzc7MTgw'
         . 'OzI1MG3ilogbWzBtG1s0ODsyOzQ5OzUwOzY4bSAgG1swbQobWzQ4OzI7NDk7NTA7NjhtIBtbMG0b'
         . 'WzM4OzI7MTY2OzIyNzsxNjFt4paIG1swbRtbMzg7MjsxNjY7MjI3OzE2MW3ilogbWzBtG1szODsy'
         . 'OzE2NjsyMjc7MTYxbeKWiBtbMG0bWzM4OzI7MTY2OzIyNzsxNjFt4paIG1swbRtbMzg7MjsxNjY7'
         . 'MjI3OzE2MW3ilogbWzBtG1szODsyOzE2NjsyMjc7MTYxbeKWiBtbMG0bWzQ4OzI7NDk7NTA7Njht'
         . 'ICAgICAgIBtbMG0bWzM4OzI7MjQzOzEzOTsxNjht4paIG1swbRtbMzg7MjsyNDM7MTM5OzE2OG3i'
         . 'logbWzBtG1szODsyOzI0MzsxMzk7MTY4beKWiBtbMG0bWzM4OzI7MjQzOzEzOTsxNjht4paIG1sw'
         . 'bRtbMzg7MjsyNDM7MTM5OzE2OG3ilogbWzBtG1szODsyOzI0MzsxMzk7MTY4beKWiBtbMG0bWzQ4'
         . 'OzI7NDk7NTA7NjhtIBtbMG0KG1s0ODsyOzQ5OzUwOzY4bSAgG1swbRtbMzg7MjsxNjY7MjI3OzE2'
         . 'MW3ilogbWzBtG1szODsyOzE2NjsyMjc7MTYxbeKWiBtbMG0bWzM4OzI7MTY2OzIyNzsxNjFt4paI'
         . 'G1swbRtbMzg7MjsxNjY7MjI3OzE2MW3ilogbWzBtG1szODsyOzE2NjsyMjc7MTYxbeKWiBtbMG0b'
         . 'WzQ4OzI7NDk7NTA7NjhtICAgICAgIBtbMG0bWzM4OzI7MjQzOzEzOTsxNjht4paIG1swbRtbMzg7'
         . 'MjsyNDM7MTM5OzE2OG3ilogbWzBtG1szODsyOzI0MzsxMzk7MTY4beKWiBtbMG0bWzM4OzI7MjQz'
         . 'OzEzOTsxNjht4paIG1swbRtbMzg7MjsyNDM7MTM5OzE2OG3ilogbWzBtG1s0ODsyOzQ5OzUwOzY4'
         . 'bSAgG1swbQobWzQ4OzI7NDk7NTA7NjhtICAbWzBtG1szODsyOzE2NjsyMjc7MTYxbeKWiBtbMG0b'
         . 'WzM4OzI7MTY2OzIyNzsxNjFt4paIG1swbRtbMzg7MjsxNjY7MjI3OzE2MW3ilogbWzBtG1szODsy'
         . 'OzE2NjsyMjc7MTYxbeKWiBtbMG0bWzM4OzI7MTY2OzIyNzsxNjFt4paIG1swbRtbMzg7MjsxNjY7'
         . 'MjI3OzE2MW3ilogbWzBtG1szODsyOzI0MzsxMzk7MTY4beKWiBtbMG0bWzM4OzI7MjQzOzEzOTsx'
         . 'Njht4paIG1swbRtbMzg7MjsyNDM7MTM5OzE2OG3ilogbWzBtG1szODsyOzI0MzsxMzk7MTY4beKW'
         . 'iBtbMG0bWzM4OzI7MjQzOzEzOTsxNjht4paIG1swbRtbMzg7MjsyNDM7MTM5OzE2OG3ilogbWzBt'
         . 'G1szODsyOzI0MzsxMzk7MTY4beKWiBtbMG0bWzM4OzI7MjQzOzEzOTsxNjht4paIG1swbRtbMzg7'
         . 'MjsyNDM7MTM5OzE2OG3ilogbWzBtG1szODsyOzI0MzsxMzk7MTY4beKWiBtbMG0bWzM4OzI7MjQz'
         . 'OzEzOTsxNjht4paIG1swbRtbNDg7Mjs0OTs1MDs2OG0gIBtbMG0KG1s0ODsyOzQ5OzUwOzY4bSAg'
         . 'ICAbWzBtG1szODsyOzE2NjsyMjc7MTYxbeKWiBtbMG0bWzM4OzI7MTY2OzIyNzsxNjFt4paIG1sw'
         . 'bRtbMzg7MjsxNjY7MjI3OzE2MW3ilogbWzBtG1szODsyOzI0MzsxMzk7MTY4beKWiBtbMG0bWzM4'
         . 'OzI7MjQzOzEzOTsxNjht4paIG1swbRtbMzg7MjsyNDM7MTM5OzE2OG3ilogbWzBtG1szODsyOzI0'
         . 'MzsxMzk7MTY4beKWiBtbMG0bWzM4OzI7MjQzOzEzOTsxNjht4paIG1swbRtbMzg7MjsyNDM7MTM5'
         . 'OzE2OG3ilogbWzBtG1szODsyOzI0MzsxMzk7MTY4beKWiBtbMG0bWzM4OzI7MjQzOzEzOTsxNjht'
         . '4paIG1swbRtbMzg7MjsyNDM7MTM5OzE2OG3ilogbWzBtG1szODsyOzI0MzsxMzk7MTY4beKWiBtb'
         . 'MG0bWzQ4OzI7NDk7NTA7NjhtICAgIBtbMG0KG1s0ODsyOzQ5OzUwOzY4bSAgICAgIBtbMG0bWzM4'
         . 'OzI7MjQzOzEzOTsxNjht4paIG1swbRtbMzg7MjsyNDM7MTM5OzE2OG3ilogbWzBtG1szODsyOzI0'
         . 'MzsxMzk7MTY4beKWiBtbMG0bWzM4OzI7MjQzOzEzOTsxNjht4paIG1swbRtbMzg7MjsyNDM7MTM5'
         . 'OzE2OG3ilogbWzBtG1szODsyOzI0MzsxMzk7MTY4beKWiBtbMG0bWzM4OzI7MjQzOzEzOTsxNjht'
         . '4paIG1swbRtbMzg7MjsyNDM7MTM5OzE2OG3ilogbWzBtG1szODsyOzI0MzsxMzk7MTY4beKWiBtb'
         . 'MG0bWzQ4OzI7NDk7NTA7NjhtICAgICAgG1swbQobWzQ4OzI7NDk7NTA7NjhtICAgICAgICAgICAg'
         . 'ICAgICAgICAgG1swbQobWzQ4OzI7NDk7NTA7NjhtICAgICAgICAgICAgICAgICAgICAgG1swbQob'
         . 'WzQ4OzI7NDk7NTA7NjhtICAgICAgICAgICAgICAgICAgICAgG1swbQobWzQ4OzI7NDk7NTA7Njht'
         . 'ICAgICAgICAgICAgICAgICAgICAgG1swbQobWzQ4OzI7NDk7NTA7NjhtICAgICAgICAgICAgICAg'
         . 'ICAgICAgG1swbQobWzQ4OzI7NDk7NTA7NjhtICAgICAgICAgICAgICAgICAgICAgG1swbQ==';

    /**
     * Same RAW capture for the empty placeholder ring,
     * `Donut::new([])->withSize(21)` (md5 f356949319ea0269bf4e8c801da6c74a —
     * necessarily equal to the S5 stripped-capture md5: renderEmpty() emits no
     * SGR at all).
     */
    private const PRE_S6_RAW_EMPTY_21 =
        'ICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAg'
         . 'ICAgICAgICAKICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgIAogICAg'
         . 'ICAgICAgICAgICAgICAgICAKICAgICAg4paR4paR4paR4paR4paR4paR4paR4paR4paRICAgICAg'
         . 'CiAgICDilpHilpHilpHilpHilpHilpHilpHilpHilpHilpHilpHilpHilpEgICAgCiAg4paR4paR'
         . '4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paRICAKICDilpHilpHi'
         . 'lpHilpHilpEgICAgICAg4paR4paR4paR4paR4paRICAKIOKWkeKWkeKWkeKWkeKWkeKWkSAgICAg'
         . 'ICDilpHilpHilpHilpHilpHilpEgCiAg4paR4paR4paR4paR4paRICAgICAgIOKWkeKWkeKWkeKW'
         . 'keKWkSAgCiAg4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR4paR'
         . '4paRICAKICAgIOKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkeKWkSAgICAKICAg'
         . 'ICAg4paR4paR4paR4paR4paR4paR4paR4paR4paRICAgICAgCiAgICAgICAgICAgICAgICAgICAg'
         . 'IAogICAgICAgICAgICAgICAgICAgICAKICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICAg'
         . 'ICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAKICAgICAgICAgICAgICAgICAgICAg';

    public function testFillStyleForegroundDefaultKeepsFilledRingBytesIdentical(): void
    {
        $expected = base64_decode(self::PRE_S6_RAW_FILLED_21, true);

        $default = Donut::mocha(self::ORACLE_DATA)->withSize(21)->render();
        $explicitDefault = Donut::mocha(self::ORACLE_DATA)->withSize(21)->withFillStyle()->render();
        $explicitNamed = Donut::mocha(self::ORACLE_DATA)
            ->withSize(21)
            ->withFillStyle(Donut::FILL_FOREGROUND)
            ->render();

        $this->assertSame(
            $expected,
            $default,
            'Fill style must default to foreground: raw bytes (SGR wraps included) unchanged.'
        );
        $this->assertSame($expected, $explicitDefault, 'withFillStyle() no-arg must equal the default.');
        $this->assertSame($expected, $explicitNamed, 'withFillStyle("foreground") must take the legacy byte path.');
    }

    public function testFillStyleForegroundDefaultKeepsPlaceholderRingBytesIdentical(): void
    {
        $expected = base64_decode(self::PRE_S6_RAW_EMPTY_21, true);

        $this->assertSame($expected, Donut::new([])->withSize(21)->render());
        $this->assertSame(
            $expected,
            Donut::new([])->withSize(21)->withFillStyle(Donut::FILL_FOREGROUND)->render()
        );
        $this->assertSame(
            $expected,
            Donut::new([])->withSize(21)->withFillStyle(Donut::FILL_BACKGROUND)->render(),
            'renderEmpty() is the uncoloured ░ placeholder ring; it has no fill to restyle and must ignore it.'
        );
    }

    public function testBackgroundFillEmitsBackgroundSgrAndNoBlocks(): void
    {
        $rendered = Donut::mocha(self::ORACLE_DATA)
            ->withSize(21)
            ->withFillStyle(Donut::FILL_BACKGROUND)
            ->render();

        $this->assertStringContainsString("\x1b[48;2;", $rendered, 'Background mode must paint runs with bg SGR.');
        $this->assertStringNotContainsString('█', $rendered, 'A pure background fill must not leave any block glyph.');
        $this->assertStringNotContainsString(
            "\x1b[38;2;",
            $rendered,
            'Nothing is glyph-painted in background mode (smooth rim off), so no fg SGR may appear.'
        );
    }

    public function testBackgroundFillCollapsesEachColorRunToASingleSgrPair(): void
    {
        $rendered = Donut::mocha(self::ORACLE_DATA)
            ->withSize(21)
            ->withFillStyle(Donut::FILL_BACKGROUND)
            ->render();
        $rows = explode("\n", $rendered);

        // Middle row (y=10) of the size-21 default-aspect ring: cells x=1..6 are
        // segment b (green, angle 180°), the hole x=7..13 is plain, x=14..19 are
        // segment a (pink, angle 0°). Each run must carry exactly one bg open and
        // one reset — and the pink run must NOT merge into the green run.
        $green = Color::hex('#A6E3A1')->toBg(ColorProfile::TrueColor);
        $pink = Color::hex('#F38BA8')->toBg(ColorProfile::TrueColor);
        $expected = ' ' . $green . '      ' . Ansi::reset() . '       ' . $pink . '      ' . Ansi::reset() . ' ';

        $this->assertSame($expected, $rows[10], 'Run-length encoding must pin the exact bg bytes per run.');

        // With every coloured segment and no quadrant cells, resets exist only at
        // run ends: one reset per toBg, nothing else.
        $this->assertSame(
            substr_count($rendered, "\x1b[48;2;"),
            substr_count($rendered, Ansi::reset()),
            'Each background run must open once and close once.'
        );
        $this->assertGreaterThan(0, substr_count($rendered, "\x1b[48;2;"));
    }

    public function testBackgroundFillKeepsQuadrantRimCellsForeground(): void
    {
        $rendered = Donut::mocha(self::ORACLE_DATA)
            ->withSize(12)
            ->withSmoothRim()
            ->withFillStyle(Donut::FILL_BACKGROUND)
            ->render();

        // Full cells (incl. mask-15 quadrants, char █) fold into bg runs; a cell
        // cannot carry two bg colours, so sub-cell runes must stay fg-painted.
        $this->assertStringNotContainsString('█', $rendered, 'Full-coverage cells must still fold into bg runs.');
        $this->assertStringContainsString("\x1b[48;2;", $rendered);

        $alternation = implode('|', array_map(
            static fn(string $rune): string => preg_quote($rune, '/'),
            self::QUADRANT_RUNES
        ));
        preg_match_all('/\x1b\[([0-9;]*)m(?=' . $alternation . ')/u', $rendered, $wraps, PREG_SET_ORDER);

        $this->assertNotEmpty(
            $wraps,
            'The size-12 smooth rim must still emit quadrant runes in background mode.'
        );
        foreach ($wraps as $wrap) {
            $this->assertStringContainsString(
                '38;2;',
                $wrap[1],
                'Every quadrant rune must be opened by a foreground SGR, never float inside a bg run.'
            );
        }

        // Run boundaries at quadrant cells still keep every open exactly closed.
        $this->assertSame(
            substr_count($rendered, "\x1b[48;2;") + substr_count($rendered, "\x1b[38;2;"),
            substr_count($rendered, Ansi::reset()),
            'Mixed fg-runes/bg-runs must keep one reset per SGR open.'
        );
    }

    public function testBackgroundFillKeepsUncolouredSegmentsAsBlocks(): void
    {
        $rendered = Donut::new([['label' => 'a', 'value' => 1]])
            ->withSize(12)
            ->withFillStyle(Donut::FILL_BACKGROUND)
            ->render();

        $this->assertStringContainsString(
            '█',
            $rendered,
            'A segment without colour has no background to paint; its blocks stay literal.'
        );
        $this->assertStringNotContainsString("\x1b[48;2;", $rendered);
    }

    public function testWithFillStyleRejectsUnknownStyle(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown donut fill style "dotted"');

        Donut::mocha(self::ORACLE_DATA)->withFillStyle('dotted');
    }

    public function testWithFillStyleReturnsNewInstanceAndThreadsThroughWithers(): void
    {
        $donut = Donut::mocha(self::ORACLE_DATA)->withSize(21);
        $before = $donut->render();

        $background = $donut->withFillStyle(Donut::FILL_BACKGROUND);

        $this->assertNotSame($donut, $background);
        $this->assertSame($before, $donut->render(), 'Original instance must be untouched.');

        $chains = [
            'withSize' => $background->withSize(12)->render(),
            'withAspect' => $background->withAspect(1.5)->render(),
            'withStartAngle' => $background->withStartAngle(45.0)->render(),
            'center withers' => $background
                ->withCenterLabel('x')
                ->withCenterValue('1')
                ->withShowPercentage(true)
                ->render(),
        ];

        foreach ($chains as $label => $rendered) {
            $this->assertStringContainsString(
                "\x1b[48;2;",
                $rendered,
                sprintf('withFillStyle(background) must survive the %s wither chain (threading lost?).', $label)
            );
            $this->assertStringNotContainsString('█', $rendered, sprintf('%s chain dropped background fill.', $label));
        }
    }

    public function testRenderModeDefaultKeepsFilledRingBytesIdentical(): void
    {
        $expected = base64_decode(self::PRE_S6_RAW_FILLED_21, true);
        $this->assertIsString($expected);

        $implicit = Donut::mocha(self::ORACLE_DATA)->withSize(21)->render();
        $explicit = Donut::mocha(self::ORACLE_DATA)->withSize(21)->withRenderMode(Donut::RENDER_FILLED)->render();

        $this->assertSame($expected, $implicit, 'S7 must not move a byte of the default (filled) render.');
        $this->assertSame($implicit, $explicit, 'withRenderMode("filled") is the default; bytes must match exactly.');
    }

    public function testRenderModeLeavesEmptyPlaceholderPathAlone(): void
    {
        $default = Donut::new([])->withSize(21)->render();
        $wireframe = Donut::new([])->withSize(21)->withRenderMode(Donut::RENDER_WIREFRAME)->render();

        $this->assertSame(
            base64_decode(self::PRE_S6_RAW_EMPTY_21, true),
            $default,
            'Empty data must keep the pre-S6 placeholder bytes on the default path.'
        );
        $this->assertSame($default, $wireframe, 'Empty data short-circuits before the render mode is consulted.');
    }

    public function testNewCreatesDonut(): void
    {
        $donut = Donut::new([
            ['label' => 'A', 'value' => 30],
            ['label' => 'B', 'value' => 70],
        ]);

        $this->assertNotNull($donut);
    }

    public function testRenderReturnsNonEmpty(): void
    {
        $donut = Donut::new([
            ['label' => 'A', 'value' => 30],
            ['label' => 'B', 'value' => 70],
        ]);

        $rendered = $donut->render();
        $this->assertNotSame('', $rendered);
    }

    public function testMochaCreatesWithColors(): void
    {
        $donut = Donut::mocha([
            ['label' => 'A', 'value' => 30],
            ['label' => 'B', 'value' => 70],
        ]);

        $rendered = $donut->render();
        $this->assertNotSame('', $rendered);
    }

    public function testGetInnerSizeReturnsSquareDimensions(): void
    {
        $donut = Donut::new([
            ['label' => 'A', 'value' => 30],
        ]);

        [$width, $height] = $donut->innerSize();
        $this->assertEquals($width, $height);
    }

    public function testEmptyDataRendersEmpty(): void
    {
        $donut = Donut::new([]);
        $this->assertNotSame('', $donut->render());
    }

    public function testWithSizeReturnsNewInstance(): void
    {
        $donut = Donut::new([
            ['label' => 'A', 'value' => 50],
        ]);

        $newDonut = $donut->withSize(30);
        $this->assertNotSame($donut, $newDonut);
    }

    public function testWithCenterLabelReturnsNewInstance(): void
    {
        $donut = Donut::new([
            ['label' => 'A', 'value' => 50],
        ]);

        $newDonut = $donut->withCenterLabel('Test');
        $this->assertNotSame($donut, $newDonut);
    }

    public function testWithShowPercentageReturnsNewInstance(): void
    {
        $donut = Donut::new([
            ['label' => 'A', 'value' => 50],
        ]);

        $newDonut = $donut->withShowPercentage(true);
        $this->assertNotSame($donut, $newDonut);
    }

    public function testWithStartAngleReturnsNewInstance(): void
    {
        $donut = Donut::new([
            ['label' => 'A', 'value' => 50],
        ]);

        $newDonut = $donut->withStartAngle(90.0);
        $this->assertNotSame($donut, $newDonut);
    }

    public function testAspectOneReproducesLegacyOutputByteExactly(): void
    {
        $rendered = Donut::mocha(self::ORACLE_DATA)
            ->withSize(21)
            ->withAspect(1.0)
            ->render();

        $this->assertSame(
            base64_decode(self::LEGACY_FILLED_21, true),
            self::stripAnsi($rendered),
            'withAspect(1.0) must be the legacy escape hatch: byte-identical ring (ANSI-stripped).'
        );
    }

    public function testDefaultAspectRingIsVisuallyRound(): void
    {
        [$width, $height] = self::ringExtents(
            self::stripAnsi(Donut::mocha(self::ORACLE_DATA)->withSize(21)->render()),
            '█'
        );

        // Horizontal diameter is kept in horizontal-cell units (19 of 21 cells),
        // vertical diameter is halved by the 2.0 aspect, so the ring spans twice
        // as many columns as rows and reads round on ~2:1 terminal cells.
        $this->assertSame(19, $width);
        $this->assertSame(9, $height);
        $this->assertEqualsWithDelta(2.0, $width / $height, 0.25);

        // Contrast: the legacy 1.0 aspect stayed a cell-square ellipse.
        [$legacyWidth, $legacyHeight] = self::ringExtents(
            self::stripAnsi(Donut::mocha(self::ORACLE_DATA)->withSize(21)->withAspect(1.0)->render()),
            '█'
        );
        $this->assertSame($legacyWidth, $legacyHeight);
    }

    public function testWithAspectReturnsNewInstanceAndLeavesOriginalUnchanged(): void
    {
        $donut = Donut::mocha(self::ORACLE_DATA)->withSize(21);
        $before = $donut->render();

        $corrected = $donut->withAspect(3.0);

        $this->assertNotSame($donut, $corrected);
        $this->assertSame($before, $donut->render(), 'Original instance must be untouched.');
        $this->assertNotSame($before, $corrected->render(), 'New aspect must change geometry.');
    }

    public function testRenderEmptyRingIsAlsoAspectCorrected(): void
    {
        $empty = static fn(float $ratio): string => self::stripAnsi(
            Donut::new([])->withSize(21)->withAspect($ratio)->render()
        );

        $this->assertSame(
            base64_decode(self::LEGACY_EMPTY_21, true),
            $empty(1.0),
            'renderEmpty() duplicates the ring loop; aspect 1.0 must reproduce its legacy shape byte-exactly.'
        );

        [$width, $height] = self::ringExtents($empty(2.0), '░');
        $this->assertEqualsWithDelta(
            2.0,
            $width / $height,
            0.25,
            'The empty placeholder ring must get the same aspect correction as the filled one.'
        );
        $this->assertNotSame($empty(1.0), $empty(2.0));
    }

    public function testSmoothRimOffKeepsPreS5FilledOutputByteIdentical(): void
    {
        $expected = base64_decode(self::PRE_S5_DEFAULT_FILLED_21, true);

        $default = self::stripAnsi(Donut::mocha(self::ORACLE_DATA)->withSize(21)->render());
        $explicitOff = self::stripAnsi(
            Donut::mocha(self::ORACLE_DATA)->withSize(21)->withSmoothRim(false)->render()
        );

        $this->assertSame($expected, $default, 'Flag default must stay OFF: legacy byte path.');
        $this->assertSame($expected, $explicitOff, 'withSmoothRim(false) must take the legacy byte path.');
    }

    public function testSmoothRimOffKeepsPlaceholderRingByteIdentical(): void
    {
        $expected = base64_decode(self::PRE_S5_DEFAULT_EMPTY_21, true);

        $this->assertSame($expected, self::stripAnsi(Donut::new([])->withSize(21)->render()));
        $this->assertSame(
            self::stripAnsi(Donut::new([])->withSize(21)->withSmoothRim()->render()),
            $expected,
            'renderEmpty() is the ░ placeholder ring and must ignore the smooth-rim flag.'
        );
    }

    public function testSmoothRimEmitsQuadrantRunesOnMidSizeDonut(): void
    {
        $rendered = self::stripAnsi(
            Donut::mocha(self::ORACLE_DATA)->withSize(12)->withSmoothRim()->render()
        );

        $emitted = array_values(array_intersect(
            self::QUADRANT_RUNES,
            array_keys(self::glyphCounts($rendered))
        ));

        $this->assertNotEmpty(
            $emitted,
            'A supersampled size-12 rim must emit at least one quadrant rune.'
        );
    }

    public function testSmoothRimOnlyEmitsDeclaredRuneSet(): void
    {
        $allowed = array_merge([' ', '█'], self::QUADRANT_RUNES);

        foreach ([12, 14, 20] as $size) {
            $rendered = self::stripAnsi(
                Donut::mocha(self::ORACLE_DATA)->withSize($size)->withSmoothRim()->render()
            );
            $unexpected = array_values(array_diff(array_keys(self::glyphCounts($rendered)), $allowed));

            $this->assertSame(
                [],
                $unexpected,
                sprintf('Size-%d smooth rim must only emit the declared 14-rune quadrant set, block, or space.', $size)
            );
        }
    }

    public function testSmoothRimNeverOverwritesHoleInteriorCells(): void
    {
        $size = 20;
        $rendered = self::stripAnsi(
            Donut::mocha(self::ORACLE_DATA)->withSize($size)->withSmoothRim()->render()
        );
        $lines = explode("\n", $rendered);
        $this->assertCount($size, $lines);

        // Mirrors render()'s geometry: centre floor(size/2), radius floor(size/2)-1,
        // innerRadius floor(radius*0.5), vertical leg scaled by the default 2.0 aspect.
        $center = intdiv($size, 2);
        $innerRadius = intdiv(intdiv($size, 2) - 1, 2);

        $checked = 0;
        foreach ($lines as $y => $line) {
            foreach (mb_str_split($line) as $x => $cell) {
                $dy = ($y - $center) * 2.0;
                $dist = sqrt((($x - $center) ** 2) + ($dy ** 2));
                if ($dist < $innerRadius) {
                    $checked++;
                    $this->assertSame(
                        ' ',
                        $cell,
                        sprintf('Hole-interior cell (%d,%d) dist=%.2f must stay blank.', $x, $y, $dist)
                    );
                }
            }
        }

        $this->assertGreaterThan(0, $checked, 'Guard: the size-20 hole must contain cells to check.');
    }

    public function testWithSmoothRimReturnsNewInstanceAndLeavesOriginalUnchanged(): void
    {
        $donut = Donut::mocha(self::ORACLE_DATA)->withSize(14);
        $before = $donut->render();

        $smooth = $donut->withSmoothRim();

        $this->assertNotSame($donut, $smooth);
        $this->assertSame($before, $donut->render(), 'Original instance must be untouched.');
        $this->assertNotSame($before, $smooth->render(), 'The flag must change geometry.');
    }

    public function testSmoothRimSurvivesWitherThreading(): void
    {
        $chains = [
            'withSize' => Donut::mocha(self::ORACLE_DATA)->withSmoothRim()->withSize(12)->render(),
            'withAspect' => Donut::mocha(self::ORACLE_DATA)->withSmoothRim()->withAspect(1.5)->render(),
            'withStartAngle' => Donut::mocha(self::ORACLE_DATA)->withSmoothRim()->withStartAngle(45.0)->render(),
            'center withers' => Donut::mocha(self::ORACLE_DATA)
                ->withSmoothRim()
                ->withCenterLabel('x')
                ->withCenterValue('1')
                ->withShowPercentage(true)
                ->render(),
        ];

        foreach ($chains as $label => $rendered) {
            $emitted = array_values(array_intersect(
                self::QUADRANT_RUNES,
                array_keys(self::glyphCounts(self::stripAnsi($rendered)))
            ));

            $this->assertNotEmpty(
                $emitted,
                sprintf('withSmoothRim must survive the %s wither chain (threading lost?).', $label)
            );
        }
    }

    public function testWithAspectRejectsZero(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid donut aspect ratio "0"; expected a finite positive float.');

        Donut::mocha(self::ORACLE_DATA)->withAspect(0.0);
    }

    public function testWithAspectRejectsNegativeRatio(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid donut aspect ratio "-2"; expected a finite positive float.');

        Donut::mocha(self::ORACLE_DATA)->withAspect(-2.0);
    }

    public function testWithAspectRejectsNaN(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid donut aspect ratio "NAN"; expected a finite positive float.');

        Donut::mocha(self::ORACLE_DATA)->withAspect(NAN);
    }

    public function testNonFiniteSegmentTotalRendersEmptyRing(): void
    {
        // Audit finding #9: a NaN segment sum is NOT <= 0, so it used to slip
        // past the empty-render guard and get divided into every sweep angle.
        // Reached through the raw constructor — the ::new() factory already
        // clamps each value (max(0.0, NAN) === 0.0 by PHP's NaN comparison).
        $ring = static fn(array $segments): Donut => new Donut($segments, 14);
        $seg = static fn(string $label, float $value): array => ['label' => $label, 'value' => $value, 'color' => null];
        $empty = $ring([$seg('A', 0.0)])->render();

        foreach ([NAN, INF, -INF] as $poison) {
            $this->assertSame(
                $empty,
                $ring([$seg('A', $poison)])->render(),
                sprintf('Segment total %s must take the empty-ring path.', var_export($poison, true))
            );
        }

        // NaN + finite pair sums to NaN — same door.
        $this->assertSame(
            $empty,
            $ring([$seg('A', NAN), $seg('B', 40.0)])->render(),
            'A NaN among finite values poisons the sum and must render empty.'
        );

        // showPercentage derives from the sum too — no sweep text either.
        $this->assertSame(
            $empty,
            $ring([$seg('A', NAN)])->withShowPercentage(true)->render(),
            'NaN total must not emit a percentage center line.'
        );

        // The factory door stays clamped: a NaN segment becomes 0 there.
        $this->assertSame(
            $empty,
            Donut::new([['label' => 'A', 'value' => NAN]])->withSize(14)->render(),
            '::new() keeps max(0.0, NAN) === 0.0 sanitisation.'
        );
    }

    public function testNonNumericSegmentValueIsRefusedAtTheFactoryDoor(): void
    {
        // Re-audit at 7860dbba9: max(0.0, $value) without a cast KEEPS a
        // non-numeric string (numeric-vs-string comparison casts the number
        // to string), so "abc" rode into the segments and warned later at
        // array_sum(). The door now throws.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid donut segment value "abc"');

        Donut::new([['label' => 'a', 'value' => 'abc']]);
    }

    public function testMochaDoorRefusesNonNumericSegmentValuesToo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid donut segment value array');

        Donut::mocha([['label' => 'a', 'value' => []], ['label' => 'b', 'value' => 2]]);
    }

    public function testNumericStringSegmentValueStillPassesTheDoor(): void
    {
        // Polarity pair: is_numeric admits numeric strings, which max() and
        // array_sum() already handle warning-free — they must NOT be refused.
        $chart = Donut::new([['label' => 'a', 'value' => '12.5'], ['label' => 'b', 'value' => '7']]);

        $this->assertIsString($chart->withSize(14)->render());
    }

    public function testWithAspectRejectsPositiveInfinity(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid donut aspect ratio "INF"; expected a finite positive float.');

        Donut::mocha(self::ORACLE_DATA)->withAspect(INF);
    }

    public function testWithAspectRejectsNegativeInfinity(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid donut aspect ratio "-INF"; expected a finite positive float.');

        Donut::mocha(self::ORACLE_DATA)->withAspect(-INF);
    }

    public function testWithAspectAcceptsTinyPositiveRatio(): void
    {
        $donut = Donut::mocha(self::ORACLE_DATA)->withSize(21);

        $corrected = $donut->withAspect(0.01);

        $this->assertNotSame($donut, $corrected, 'withAspect must return a new instance.');

        $accessor = new \ReflectionMethod($corrected, 'aspect');
        $accessor->setAccessible(true);

        $this->assertSame(
            0.01,
            $accessor->invoke($corrected),
            'aspect() must read the accepted tiny positive ratio back verbatim.'
        );
    }

    public function testCenterTextDefaultsEmitNothingAndLabelAloneIsNotATrigger(): void
    {
        $oracle = Donut::mocha(self::ORACLE_DATA)->withSize(21);

        $this->assertSame(
            base64_decode(self::PRE_S6_RAW_FILLED_21, true),
            $oracle->render(),
            'All three center knobs at their defaults must keep the raw default render byte-identical.'
        );
        $this->assertSame(
            $oracle->render(),
            $oracle->withCenterLabel('Solo')->render(),
            'Q1: text renders only from centerValue/showPercentage — a lone centerLabel stays invisible.'
        );
    }

    public function testCenterValueRendersCenteredInHole(): void
    {
        $rendered = Donut::new([
            ['label' => 'A', 'value' => 30],
            ['label' => 'B', 'value' => 70],
        ])->withSize(21)->withCenterValue('42')->render();
        // SC-DD02: the field background is live, so these pins read the frame
        // as CELLS (colours stripped) — the geometry claim they make is about
        // where the readout sits, not about how the SGR is spelled.
        $lines = explode("\n", self::stripAnsi($rendered));

        $this->assertCount(21, $lines, 'Center text must not add or drop rows.');

        // Uncoloured segments render bare blocks: row 10 is the center row,
        // hole columns 7-13 (innerRadius 4 around centerX 10); '42' (2 chars)
        // centers left-biased onto columns 9-10.
        $this->assertSame(' ██████  42   ██████ ', $lines[10]);
        $this->assertSame(1, substr_count(self::stripAnsi($rendered), '4'));
        $this->assertSame(1, substr_count(self::stripAnsi($rendered), '2'));
    }

    public function testShowPercentageFallsBackToFirstSegmentShareAndCenterValueTakesPrecedence(): void
    {
        $donut = Donut::new([
            ['label' => 'A', 'value' => 30],
            ['label' => 'B', 'value' => 70],
        ])->withSize(21);
        // Cell read, not byte read — see testCenterValueRendersCenteredInHole.
        $centerRow = static fn(string $rendered): string => self::stripAnsi(explode("\n", $rendered)[10]);

        $this->assertSame(
            ' ██████  30%  ██████ ',
            $centerRow($donut->withShowPercentage(true)->render()),
            'showPercentage with no centerValue must render the first segment share as an integer percent.'
        );
        $this->assertSame(
            ' ██████  99   ██████ ',
            $centerRow($donut->withShowPercentage(true)->withCenterValue('99')->render()),
            'centerValue wins over showPercentage for the primary line.'
        );

        $thirds = Donut::new(self::ORACLE_DATA)->withSize(21)->withShowPercentage(true)->render();
        $this->assertStringContainsString(
            '  33%  ',
            $centerRow($thirds),
            'One third of the total must number_format(…, 0) to "33%".'
        );
    }

    public function testCenterValueIsTruncatedToTheHoleRowSpan(): void
    {
        $rendered = Donut::new([['label' => 'A', 'value' => 1]])
            ->withSize(21)
            ->withCenterValue('日本語テキストデス')
            ->render();
        $line = self::stripAnsi(explode("\n", $rendered)[10]);

        // Cell budget, not codepoint budget (finding sugar-dashboard-191):
        // this hole row spans 7 CELLS, so the truthful cut is the widest
        // whole-cell prefix that fits - '日本語テ' (2+2+2+1 cells). A
        // codepoint slicer let seven codepoints (12 cells) eat four extra
        // hole columns; the old pin recorded that overflow.
        $this->assertStringContainsString('日本語', $line, 'six-cell run is what the seven-cell hole can hold (テ is a wide glyph)');
        $this->assertStringNotContainsString('テ', $line, 'the cell-budget cut must drop the fourth codepoint');
        $this->assertSame(21, Width::string($line), 'Row must hold exactly 21 CELLS.');
    }

    public function testDownstreamReportedThreeCharReadoutSurvivesSizeTwelve(): void
    {
        // candy-sql MeterCell::viewRound documented workaround: "Donut
        // truncates center text to the hole span, and at the former size 12
        // the live page clipped '85%' to '85'". Size 12 → radius 5 →
        // innerRadius 2 → the center hole row spans exactly 3 columns, which
        // is where '85%' belongs.
        $centerRow = static function (Donut $donut, int $size): string {
            // Cells, not bytes: the field background paints since SC-DD02.
            $lines = explode("\n", self::stripAnsi($donut->render()));

            return $lines[intdiv($size, 2)];
        };
        $ring = static fn(): Donut => Donut::new([
            ['label' => 'used', 'value' => 85.0],
            ['label' => 'free', 'value' => 15.0],
        ])->withSize(12);

        $this->assertStringContainsString(
            '85%',
            $centerRow($ring()->withCenterValue('85%'), 12),
            'A three-column hole must keep a three-codepoint readout whole (downstream Q7 defect).'
        );

        // Honest geometry still clips: a 4-codepoint readout cannot fit the
        // size-12 center row's 3 blank cells, and it must cut clean at the
        // hole edge — never smear into a ring cell.
        $clipped = $centerRow($ring()->withCenterValue('100%'), 12);
        $this->assertStringContainsString('100', $clipped);
        $this->assertStringNotContainsString('%', $clipped, 'The 4th codepoint belongs to the ring column.');

        // One size up the hole row spans 5 columns and the four-char readout
        // the downstream shipped (size 14 "100%") keeps rendering whole.
        $this->assertStringContainsString(
            '100%',
            $centerRow(Donut::new([
                ['label' => 'used', 'value' => 100.0],
                ['label' => 'free', 'value' => 0.0001],
            ])->withSize(14)->withCenterValue('100%'), 14),
        );
    }

    public function testCenterLabelRendersOnSecondLineBelowPrimary(): void
    {
        $rendered = Donut::new([['label' => 'A', 'value' => 1]])
            ->withSize(21)
            ->withCenterValue('7')
            ->withCenterLabel('LB')
            ->render();

        // Cells, not bytes — see testCenterValueRendersCenteredInHole.
        $frame = self::stripAnsi($rendered);
        $lines = explode("\n", $frame);

        $this->assertSame('   7   ', mb_substr($lines[10], 7, 7), 'Primary sits centered on the center row.');
        $this->assertSame('  LB   ', mb_substr($lines[11], 7, 7), 'Label takes the line directly below, centered.');
        $this->assertSame(1, substr_count($frame, 'L'));
    }

    public function testCenterTextOmittedWhenHoleTooNarrow(): void
    {
        // Size 8: radius 3 → innerRadius 1 → the center row's hole is a
        // single blank cell: only the first codepoint fits (post-audit the
        // old `diameter - 2` cap emitted nothing here at all).
        $tiny = Donut::new([['label' => 'A', 'value' => 1]])->withSize(8);
        $tinyTexted = $tiny->withCenterValue('AB')->withCenterLabel('CD')->render();
        $this->assertSame($tiny->render(), $tiny->withCenterValue('')->render(), 'Empty value stays invisible.');
        $this->assertSame(1, substr_count($tinyTexted, 'A'), 'The single hole cell takes exactly one glyph.');
        $this->assertSame(0, substr_count($tinyTexted, 'B'), 'The 2nd codepoint cannot fit a 1-cell row.');
        $this->assertSame(
            substr_count($tiny->render(), '█'),
            substr_count($tinyTexted, '█'),
            'The size-8 ring stays whole under the 1-cell center text.'
        );

        // Size 10: innerRadius 2 → primary fits (2 cells) but the row below is
        // entirely ring at aspect 2.0, so the label is omitted, not smeared.
        $small = Donut::new([['label' => 'A', 'value' => 1]])->withSize(10);
        // Cells, not bytes — the field background paints since SC-DD02.
        $withBoth = explode("\n", Ansi::strip($small->withCenterValue('AB')->withCenterLabel('CD')->render()));

        $this->assertSame(' ███AB ███', $withBoth[5]);
        $this->assertSame(0, substr_count(implode('', $withBoth), 'C'), 'Label must be omitted on the narrow hole.');
        $this->assertSame(
            Ansi::strip(explode("\n", $small->render())[6]),
            $withBoth[6],
            'The ring row under the center must stay untouched when the label is dropped.'
        );

        // Row-fit case: at aspect 3.0 the size-21 hole row under the center is
        // only 5 cells wide while the diameter budget allows 6 — the label
        // must re-truncate to the row's own span (cols 8-12), never smear a
        // character into a ring column and leave a gap.
        $wide = Donut::new([['label' => 'A', 'value' => 1]])
            ->withSize(21)
            ->withAspect(3.0)
            ->withCenterValue('V')
            ->withCenterLabel('ABCDE12')
            ->render();
        $wideLine = explode("\n", self::stripAnsi($wide))[11];

        $this->assertSame('ABCDE', mb_substr($wideLine, 8, 5), 'Label must cut to the 5-cell hole span of its row.');
        $this->assertSame('█', mb_substr($wideLine, 7, 1), 'Column 7 is ring on that row and must stay a block.');
    }

    public function testCenterTextNeverOverwritesRingCells(): void
    {
        $oracle = Donut::mocha(self::ORACLE_DATA)->withSize(21);
        $bare = self::stripAnsi($oracle->render());
        $texted = self::stripAnsi(
            $oracle->withCenterValue(str_repeat('V', 20))->withCenterLabel(str_repeat('L', 20))->render()
        );

        $this->assertSame(
            substr_count($bare, '█'),
            substr_count($texted, '█'),
            'Overlong center text must be truncated, never painted over the ring.'
        );

        $center = intdiv(21, 2);
        $innerRadius = intdiv(intdiv(21, 2) - 1, 2);
        $checked = 0;
        foreach (explode("\n", $texted) as $y => $line) {
            foreach (mb_str_split($line) as $x => $cell) {
                if ($cell === 'V' || $cell === 'L') {
                    $checked++;
                    $dist = sqrt((($x - $center) ** 2) + ((($y - $center) * 2.0) ** 2));
                    $this->assertLessThan(
                        (float) $innerRadius,
                        $dist,
                        sprintf('Text glyph "%s" at (%d,%d) dist=%.2f escaped the hole.', $cell, $x, $y, $dist)
                    );
                }
            }
        }

        $this->assertSame(14, $checked, 'Both lines must contribute exactly their 7-cell hole-row truncation.');
    }

    public function testWireframeAndEmptyDonutEmitNoCenterText(): void
    {
        $oracle = Donut::mocha(self::ORACLE_DATA)->withSize(21);
        $bareWireframe = $oracle->withRenderMode(Donut::RENDER_WIREFRAME)->render();
        $knobbedWireframe = $oracle
            ->withRenderMode(Donut::RENDER_WIREFRAME)
            ->withCenterValue('42')
            ->withCenterLabel('x')
            ->withShowPercentage(true)
            ->render();

        $this->assertSame($bareWireframe, $knobbedWireframe, 'Wireframe stays shape-only (Q1); center text belongs to the filled path.');

        $this->assertSame(
            base64_decode(self::PRE_S6_RAW_EMPTY_21, true),
            Donut::new([])
                ->withSize(21)
                ->withCenterValue('42')
                ->withCenterLabel('x')
                ->withShowPercentage(true)
                ->render(),
            'The empty placeholder ring must ignore every center knob byte-for-byte.'
        );
    }

    /**
     * Per-glyph occurrence census of an ANSI-stripped render (row separators excluded).
     *
     * @return array<string, int>
     */
    private static function glyphCounts(string $stripped): array
    {
        $counts = [];
        foreach (explode("\n", $stripped) as $line) {
            foreach (mb_str_split($line) as $cell) {
                $counts[$cell] = ($counts[$cell] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Strip SGR color sequences so geometry comparisons are font-independent.
     */
    private static function stripAnsi(string $rendered): string
    {
        return (string) preg_replace('/\x1b\[[0-9;]*m/', '', $rendered);
    }

    /**
     * Bounding box (in cells) of every $glyph occurrence in an ANSI-stripped render.
     *
     * @return array{0: int, 1: int} [width, height]
     */
    private static function ringExtents(string $stripped, string $glyph): array
    {
        $minX = PHP_INT_MAX;
        $maxX = -1;
        $minY = PHP_INT_MAX;
        $maxY = -1;

        foreach (explode("\n", $stripped) as $y => $line) {
            foreach (mb_str_split($line) as $x => $cell) {
                if ($cell === $glyph) {
                    $minX = min($minX, $x);
                    $maxX = max($maxX, $x);
                    $minY = min($minY, $y);
                    $maxY = max($maxY, $y);
                }
            }
        }

        if ($maxX < $minX) {
            throw new \LogicException(sprintf('ringExtents(): glyph "%s" not found in render', $glyph));
        }

        return [$maxX - $minX + 1, $maxY - $minY + 1];
    }
}
