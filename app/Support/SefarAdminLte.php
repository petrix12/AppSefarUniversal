<?php

namespace App\Support;

use App\Services\NavigationLayout;
use JeroenNoten\LaravelAdminLte\AdminLte;
use JeroenNoten\LaravelAdminLte\Events\BuildingMenu;

class SefarAdminLte extends AdminLte
{
    protected function buildMenu()
    {
        $items=app(NavigationLayout::class)->menu(auth()->user());
        $counts=auth()->user()?app(\App\Services\CommunicationInbox::class)->counts(auth()->user()):['pending'=>0];
        $decorate=function (array $items) use (&$decorate,$counts): array {
            foreach ($items as &$item) {
                if (($item['route']??null)==='communications.index' && $counts['pending']>0) {
                    $item['label']=$counts['pending']; $item['label_color']='warning';
                }
                if (isset($item['submenu'])) $item['submenu']=$decorate($item['submenu']);
            }
            return $items;
        };
        $this->menuBuilder->add(...$decorate($items));
        event(new BuildingMenu($this->menuBuilder));
    }
}
