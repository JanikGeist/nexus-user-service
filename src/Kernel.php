<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait {
        getBuildDir as private microKernelBuildDir;
    }

    /**
     * The read-only build (compiled container, routes, Doctrine proxies and
     * metadata) lives apart from the runtime cache: the image warms it at build
     * time, and production mounts tmpfs only over var/cache and var/log, so the
     * first request after a deploy finds it ready. APP_BUILD_DIR still wins.
     */
    public function getBuildDir(): string
    {
        if (isset($_SERVER['APP_BUILD_DIR'])) {
            return $this->microKernelBuildDir();
        }

        return $this->getProjectDir() . '/var/build/' . $this->environment;
    }
}
