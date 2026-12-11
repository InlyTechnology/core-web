<?php

namespace Inly\CoreWeb\Preview;

use Statamic\StaticCaching\NoCache\Region;
use Statamic\StaticCaching\NoCache\RegionNotFound;
use Statamic\StaticCaching\NoCache\Session;
use Statamic\StaticCaching\NoCache\StringRegion;
use Statamic\StaticCaching\NoCache\ViewRegion;

/**
 * Statamic's nocache session for a preview render: regions are kept for this
 * request only. The stock session writes each region, with the view's
 * variables, under a key the public cached page reads too, so a preview's
 * unsaved values would reach the next visitor.
 */
final class PreviewNoCacheSession extends Session
{
    /** @var array<string, Region> */
    private array $kept = [];

    // Kept as it is pushed: from Statamic 6.43 the stock session holds a region back until write(), which this one never does.
    public function pushRegion($contents, $context, $extension): StringRegion
    {
        return $this->keep(parent::pushRegion($contents, $context, $extension));
    }

    public function pushView($view, $context): ViewRegion
    {
        return $this->keep(parent::pushView($view, $context));
    }

    public function region(string $key): Region
    {
        return $this->kept[$key] ?? throw new RegionNotFound($key);
    }

    public function write()
    {
        //
    }

    public function restore()
    {
        return $this;
    }

    // Before Statamic 6.43 the stock session stores each region here as it is pushed.
    protected function cacheRegion(Region $region)
    {
        //
    }

    /**
     * @template T of Region
     *
     * @param  T  $region
     * @return T
     */
    private function keep(Region $region): Region
    {
        return $this->kept[$region->key()] = $region;
    }
}
