<?php
declare(strict_types=1);

namespace App\Services;

/** No AI provider could answer; the message explains why in plain words. */
final class AiUnavailable extends \RuntimeException
{
}
