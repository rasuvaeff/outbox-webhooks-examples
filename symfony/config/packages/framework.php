<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'secret' => 'not-used-by-this-example',
        'http_method_override' => false,
        'handle_all_throwables' => true,
        'php_errors' => ['log' => true],
        'http_client' => [
            // a webhook request never follows a redirect and never waits long
            'default_options' => ['max_redirects' => 0, 'timeout' => 5],
        ],
    ]);
};
