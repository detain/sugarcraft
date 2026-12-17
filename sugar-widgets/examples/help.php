<?php

declare(strict_types=1);

/**
 * Help — render the short and full help views from a sample
 * KeyMap.
 *
 *   php examples/help.php
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Widgets\Help\Help;
use SugarCraft\Widgets\Key\Binding;
use SugarCraft\Widgets\Key\Help as HelpLabel;
use SugarCraft\Widgets\Key\KeyMap;

$bind = static fn(array $keys, string $label, string $desc) =>
    Binding::new($keys, new HelpLabel($label, $desc));

$keymap = new class($bind) implements KeyMap {
    public function __construct(private \Closure $bind) {}

    public function shortHelp(): array
    {
        $b = $this->bind;
        return [
            $b(['up', 'k'],    '↑/k',   'up'),
            $b(['down', 'j'],  '↓/j',   'down'),
            $b(['enter'],      'enter', 'select'),
            $b(['?'],          '?',     'help'),
            $b(['q'],          'q',     'quit'),
        ];
    }

    public function fullHelp(): array
    {
        $b = $this->bind;
        return [
            [$b(['up', 'k'],   '↑/k',   'move up'),
             $b(['down', 'j'], '↓/j',   'move down'),
             $b(['g'],         'g',     'top'),
             $b(['G'],         'G',     'bottom')],
            [$b(['/'],         '/',     'filter'),
             $b(['enter'],     'enter', 'select'),
             $b(['esc'],       'esc',   'cancel')],
            [$b(['?'],         '?',     'toggle help'),
             $b(['q'],         'q',     'quit')],
        ];
    }
};

$help = Help::new();

echo "\x1b[36mShort view (one line)\x1b[0m\n";
echo $help->shortView($keymap) . "\n\n";

echo "\x1b[36mFull view (grouped columns)\x1b[0m\n";
echo $help->fullView($keymap) . "\n";
