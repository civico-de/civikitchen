<?php

use Civi\Example\Attempt;
use Symfony\Component\DependencyInjection\ContainerBuilder;

function widget_civicrm_container(ContainerBuilder $container): void
{
    $container->register('widget.attempt', Attempt::class)->addTag('event_subscriber');
}
