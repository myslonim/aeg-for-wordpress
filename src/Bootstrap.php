<?php

namespace AEG;

class Bootstrap
{
    public function run(): void
    {
        $kernel = new Kernel();
        $kernel->boot();

        Hooks::register();
    }
} 