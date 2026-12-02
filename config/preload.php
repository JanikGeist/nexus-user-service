<?php

// Loaded by opcache.preload in the production image (docker/php/prod.ini): the
// class list the container dump writes next to the compiled container.
if (file_exists(dirname(__DIR__).'/var/build/prod/App_KernelProdContainer.preload.php')) {
    require dirname(__DIR__).'/var/build/prod/App_KernelProdContainer.preload.php';
}
