<?php

declare(strict_types=1);

/** Installierte Module (Ordner modules/), soweit die aktuelle Rolle sie sehen darf */
class ModuleController extends BaseController
{
    // GET /api/modules  –  [{ name, title, version, script, style }]
    public function index(): void
    {
        $this->json(Modules::forFrontend());
    }
}
