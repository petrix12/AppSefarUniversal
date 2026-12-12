<?php

namespace App\Support;

use App\Services\NavigationLayout;
use JeroenNoten\LaravelAdminLte\AdminLte;
use JeroenNoten\LaravelAdminLte\Events\BuildingMenu;

class SefarAdminLte extends AdminLte
{
    protected function buildMenu()
    {
        $this->menuBuilder->add(...app(NavigationLayout::class)->menu(auth()->user()));
        event(new BuildingMenu($this->menuBuilder));
    }
}
