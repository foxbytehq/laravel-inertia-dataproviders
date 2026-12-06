<?php

namespace Foxbyte\InertiaDataProviders\Tests\Fixtures;

use Foxbyte\InertiaDataProviders\DataProvider;
use Inertia\LazyProp;

class LazyPropDataProvider extends DataProvider
{
    public function lazyProp(): LazyProp
    {
        return new LazyProp(fn () => 'lazy value');
    }
}
