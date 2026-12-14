<?php

/**
 * Copyright 2018 Google Inc.
 *
 * This program is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License version 2 as published by the
 * Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY
 * or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public
 * License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc., 51
 * Franklin Street, Fifth Floor, Boston, MA 02110-1301, USA.
 */

namespace Drupal\Tests\apigee_edge\FunctionalJavascript;

use Drupal\Core\Url;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\apigee_edge\Traits\ApigeeEdgeFunctionalTestTrait;
use Drupal\apigee_edge\Plugin\EdgeKeyTypeInterface;

/**
 * Base class for functional javascript tests.
 */
abstract class ApigeeEdgeFunctionalJavascriptTestBase extends WebDriverTestBase {

  use ApigeeEdgeFunctionalTestTrait;

  /**
   * For tests relying on no markup at all or at least no core markup.
   *
   * @var string
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Skipping the test if instance type is Public.
    $instance_type = getenv('APIGEE_EDGE_INSTANCE_TYPE');
    if (!empty($instance_type) && $instance_type === EdgeKeyTypeInterface::INSTANCE_TYPE_HYBRID) {
      $this->markTestSkipped('This test suite is expecting a PUBLIC instance type.');
    }
    if (!static::$mock_api_client_ready && empty(getenv('APIGEE_INTEGRATION_ENABLE'))) {
      $this->markTestSkipped('Online test skipped: APIGEE_INTEGRATION_ENABLE is not enabled.');
    }
    parent::setUp();
    $this->initTestEnv();
  }

  /**
   * {@inheritdoc}
   */
  public function createScreenshot($filename_prefix = '', $set_background_color = TRUE) {
    $log_dir = getenv('APIGEE_EDGE_TEST_LOG_DIR');
    if (!$log_dir) {
      $log_dir = $this->container->get('file_system')->realpath('public://');
    }
    $screenshots_dir = $log_dir . '/screenshots';
    if (!is_dir($screenshots_dir)) {
      mkdir($screenshots_dir, 0777, TRUE);
    }
    /** @var \Drupal\Core\Database\Connection $database */
    $database = $this->container->get('database');
    $test_id = str_replace('test', '', $database->getPrefix());
    // Add table suffix (test id) to the file name and ensure the generated
    // file name is unique.
    $filename = \Drupal::service('file_system')
      ->createFilename("{$filename_prefix}-{$test_id}.png", $screenshots_dir);
    // Also create a log entry because that way we can understand the state of
    // the system before a screenshot got created more easily from logs.
    $this->container->get('logger.factory')->get('apigee_edge_test')->debug("Creating new screenshot: {$filename}.");
    parent::createScreenshot($filename, $set_background_color);
  }

  /**
   * {@inheritdoc}
   */
  protected function drupalLogout() {
    $assert_session = $this->assertSession();
    $destination = Url::fromRoute('user.page')->toString();
    $this->drupalGet(Url::fromRoute('user.logout.confirm', options: ['query' => ['destination' => $destination]]));
    // Target the submit button using the name rather than the value to work
    // regardless of the user interface language.
    $this->submitForm([], 'op', 'user-logout-confirm');

    // Wait for the login form to appear before asserting the fields.
    // The 'name' field is typically the username field on the login form.
    $this->getSession()->wait(10000, "document.querySelector('input[name=\"name\"]')");

    $assert_session->fieldExists('name');
    $assert_session->fieldExists('pass');

    $this->drupalResetSession();
  }

}
