<?php

/**
 * GSE local protocol (not in upstream GameQ): Starbound answers the standard Source query.
 */

namespace GameQ\Protocols;

/**
 * Class Starbound
 *
 * @package GameQ\Protocols
 */
class Starbound extends Source
{
    /**
     * String name of this protocol class
     *
     * @var string
     */
    protected string $name = 'starbound';

    /**
     * Longer string name of this protocol class
     *
     * @var string
     */
    protected string $name_long = 'Starbound';
}
