<?php

declare(strict_types=1);

/**
 * Picture — render a small RGB grid as a Sixel image.
 *
 * Most VHS-recordable terminals don't actually render Sixel
 * (vhs uses ttyd, which dumps the raw escape bytes). This demo
 * shows the encoded output as labeled hex so you can see the
 * structure even when the renderer can't paint it.
 *
 *   php examples/picture.php
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Charts\Picture\Picture;
use SugarCraft\Charts\Picture\Protocol;
use SugarCraft\Charts\Support\ColorLadder;
use SugarCraft\Core\Util\Color;
use SugarCraft\Style\Style;

// Headers go through sugar-style + the ColorLadder guard so NO_COLOR=1
// emits plain text, not raw SGR (sugar-charts-041).
$heading = static fn (string $text): string => ColorLadder::guard(
    Style::new()->fg(Color::parse('cyan'))->render($text)
);

// 16×6 gradient (red→blue, top→bottom darker)
$pixels = [];
for ($y = 0; $y < 6; $y++) {
    $row = [];
    for ($x = 0; $x < 16; $x++) {
        $r = (int) (255 * (1 - $x / 15));
        $b = (int) (255 * ($x / 15));
        $g = (int) (255 * (1 - $y / 5) * 0.3);
        $row[] = Color::rgb($r, $g, $b);
    }
    $pixels[] = $row;
}

echo $heading('Sixel encoding for a 16×6 gradient') . "\n";
$picture = Picture::fromGrid($pixels)->withProtocol(Protocol::Sixel);
$bytes = $picture->view();
printf("  encoded length: %d bytes\n", strlen($bytes));
// 40 bytes hex-encode to 80 chars, so one label+payload line overflowed
// the COLUMNS=80 budget (105 cells). The label sits above two indented
// 40-char rows — same annotation, every line within budget
// (sugar-charts-016).
echo "  first 80 bytes (hex):\n";
foreach (str_split(bin2hex(substr($bytes, 0, 40)), 40) as $hexRow) {
    echo "    " . $hexRow . "\n";
}
echo "\n";

// Picture::detect() picks the right protocol based on $TERM /
// $TERM_PROGRAM at the moment of the call.
$detected = Picture::detect();
$term = getenv('TERM') ?: '?';
echo $heading("Protocol auto-detect (TERM = {$term})") . "\n";
echo "  → " . ($detected?->value ?? 'none — no compatible protocol detected') . "\n";
