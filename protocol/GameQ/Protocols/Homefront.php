<?php

/**
 * GSE local protocol (not in upstream GameQ): Homefront answers the standard Source query.
 */

namespace GameQ\Protocols;

/**
 * Class Homefront
 *
 * @package GameQ\Protocols
 */
class Homefront extends Source
{
    /**
     * String name of this protocol class
     *
     * @var string
     */
    protected string $name = 'homefront';

    /**
     * Longer string name of this protocol class
     *
     * @var string
     */
    protected string $name_long = 'Homefront';
}
