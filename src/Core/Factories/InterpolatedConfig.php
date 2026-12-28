<?php

namespace Touch\Core\Factories;

use Noodlehaus\Config as NoodlehausConfig;
use Noodlehaus\Parser\ParserInterface;

/**
 * The config of an application: Noodlehaus's, with the environment variables replaced as the file is loaded. Its data
 * is protected and set() splits the keys on dots, so a subclass is the way to change every value.
 *
 * @internal
 */
final class InterpolatedConfig extends NoodlehausConfig
{
    /**
     * @param string|array $path
     */
    #[\Override]
    protected function loadFromFile($path, ?ParserInterface $parser = null): void
    {
        parent::loadFromFile($path, $parser);
        $this->data = EnvInterpolator::interpolate((array) $this->data);
    }
}
