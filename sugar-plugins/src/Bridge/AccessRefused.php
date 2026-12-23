<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

/** Nothing was asked of the host, because nobody who may ask it stood behind the call. For the log only. */
final class AccessRefused extends \RuntimeException
{
}
