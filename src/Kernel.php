<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function getCacheDir(): string
    {
        // var/ is shared by immutable host releases; compiled containers must not be.
        $release = substr(hash('sha256', $this->getProjectDir()), 0, 16);
        return $this->getProjectDir().'/var/cache/releases/'.$release.'/'.$this->environment;
    }
}
