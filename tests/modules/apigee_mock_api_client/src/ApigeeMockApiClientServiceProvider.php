<?php

/*
 * Copyright 2018 Google Inc.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * version 2 as published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston,
 * MA 02110-1301, USA.
 */

namespace Drupal\apigee_mock_api_client;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Class ApigeeMockClientServiceProvider.
 *
 * @todo replace this with a service decorator that injects the apigee_mock_api_client.mock_http_client_factory dependency.
 * @see https://github.com/apigee/apigee-edge-drupal/pull/79#discussion_r229186448
 *
 * This class is automatically picked up by the container builder.
 * @see: https://www.drupal.org/docs/8/api/services-and-dependency-injection/altering-existing-services-providing-dynamic-services.
 */
class ApigeeMockApiClientServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    $mock_factory = new Reference('apigee_mock_api_client.mock_http_client_factory');
    // Override the ClientFactory with our mock client factory, including on
    // SDKConnector decorators when apigee_edge_debug or apigee_edge_test are
    // installed alongside apigee_mock_api_client.
    $container->getDefinition('apigee_edge.sdk_connector')
      ->replaceArgument(0, $mock_factory);
    if ($container->hasDefinition('apigee_edge_debug.sdk_connector')) {
      $container->getDefinition('apigee_edge_debug.sdk_connector')
        ->replaceArgument(1, $mock_factory);
    }
    if ($container->hasDefinition('apigee_edge_test.sdk_connector')) {
      $container->getDefinition('apigee_edge_test.sdk_connector')
        ->replaceArgument(2, $mock_factory);
    }
  }

}
