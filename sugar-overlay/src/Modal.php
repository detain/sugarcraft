<?php

declare(strict_types=1);

namespace SugarCraft\Overlay;

use SugarCraft\Core\Msg\KeyMsg;

/**
 * One modal layer a {@see ModalStack} paints and routes keys to.
 *
 * A modal is a value: handleKey() answers with a {@see KeyStep} (keep the
 * next modal, or close) rather than mutating itself, the same shape as a
 * TEA update().
 */
interface Modal
{
    /**
     * The modal's body for a canvas of $cols x $rows cells. The stack places
     * it with the layer's {@see Placement} and veil (dim, border); the modal
     * only decides what it shows and may size itself to the canvas.
     */
    public function render(int $cols, int $rows): string;

    /**
     * React to a key while this modal is on top.
     *
     * @return KeyStep keep($next) replaces this layer, close() pops it;
     *         either arm may carry a command for the host to run
     */
    public function handleKey(KeyMsg $msg): KeyStep;
}
