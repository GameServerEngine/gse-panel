<?php

/**
 * GSE compatibility adapter for GameQ 5.x.
 *
 * The vendored GameQ files in this directory are unmodified upstream code (see VERSION). This class
 * keeps the method names the panel used with the old GameQ copy (setFilter(), requestData()) so
 * existing callers keep working, and is the one place for GSE-specific behaviour.
 *
 * GSE local files in this directory (everything else is upstream):
 *   GseGameQ.php, GameQMonitor.php, functions.php, Protocols/Homefront.php, Protocols/Starbound.php
 */

namespace GameQ;

class GseGameQ extends GameQ
{
    /**
     * Old GameQ name for addFilter().
     *
     * @param string $filterName
     * @param array  $options
     * @return $this
     */
    public function setFilter($filterName, $options = [])
    {
        return $this->addFilter($filterName, (array)$options);
    }

    /**
     * Old GameQ name for process().
     *
     * @return array
     */
    public function requestData()
    {
        return $this->process();
    }
}
