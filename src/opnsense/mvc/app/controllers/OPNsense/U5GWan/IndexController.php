<?php

namespace OPNsense\U5GWan;

use OPNsense\Base\IndexController as BaseIndexController;

class IndexController extends BaseIndexController
{
    public function indexAction(): void
    {
        $this->view->pick('OPNsense/U5GWan/index');
        $this->view->setupForm = $this->getForm('setup');
    }
}
