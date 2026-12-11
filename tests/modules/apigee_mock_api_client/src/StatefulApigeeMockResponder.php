<?php

/**
 * Copyright 2026 Google Inc.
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

namespace Drupal\apigee_mock_api_client;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Opt-in database-backed stateful responder simulating Apigee REST endpoints.
 *
 * Backed directly by Drupal's key_value store (bypassing State's cross-request
 * memory/bootstrap cache) so mutations made in the PHPUnit runner process and
 * in browser child requests stay consistent during functional tests.
 */
class StatefulApigeeMockResponder {

  /**
   * Key-value collection storing responder state.
   */
  public const COLLECTION = 'apigee_mock_api_client.stateful';

  /**
   * JSON content-type header returned on API responses.
   */
  private const JSON_HEADERS = ['content-type' => 'application/json;charset=utf-8'];

  /**
   * The key-value factory.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueFactoryInterface
   */
  protected KeyValueFactoryInterface $keyValue;

  /**
   * The UUID generator.
   *
   * @var \Drupal\Component\Uuid\UuidInterface
   */
  protected UuidInterface $uuid;

  /**
   * Constructs a StatefulApigeeMockResponder.
   *
   * @param \Drupal\Core\KeyValueStore\KeyValueFactoryInterface $key_value
   *   The key-value factory.
   * @param \Drupal\Component\Uuid\UuidInterface $uuid
   *   The UUID generator.
   */
  public function __construct(KeyValueFactoryInterface $key_value, UuidInterface $uuid) {
    $this->keyValue = $key_value;
    $this->uuid = $uuid;
  }

  /**
   * Enables and initializes clean stateful mock storage.
   *
   * @param bool $apigeex
   *   TRUE to emulate an Apigee X (CLOUD) organization, FALSE for Edge.
   * @param array $auth_config
   *   Optional expected credentials map (`username`, `password`) to enforce on
   *   mocked HTTP requests.
   */
  public function enable(bool $apigeex = FALSE, array $auth_config = []): void {
    $store = $this->keyValue->get(self::COLLECTION);
    $store->set('enabled', TRUE);
    $store->set('apigeex', $apigeex);
    $store->set('auth_config', $auth_config);
    $store->set('data', $this->emptyData());
  }

  /**
   * Disables and clears stateful mock storage.
   */
  public function disable(): void {
    $this->keyValue->get(self::COLLECTION)->deleteAll();
  }

  /**
   * Returns whether stateful fallback handling is enabled for the active test.
   */
  public function isEnabled(): bool {
    return (bool) $this->keyValue->get(self::COLLECTION)->get('enabled', FALSE);
  }

  /**
   * Handles a mocked Apigee REST request against persisted test state.
   *
   * @param \Psr\Http\Message\RequestInterface $request
   *   Incoming HTTP request.
   *
   * @return \Psr\Http\Message\ResponseInterface
   *   Simulated Apigee REST response.
   */
  public function handle(RequestInterface $request): ResponseInterface {
    $method = strtoupper($request->getMethod());
    $path = $request->getUri()->getPath();
    parse_str($request->getUri()->getQuery(), $query);

    $store = $this->keyValue->get(self::COLLECTION);
    $auth_config = $store->get('auth_config', []);
    if (!empty($auth_config)) {
      $auth_response = $this->enforceAuthConfig($request, $method, $path, $auth_config);
      if ($auth_response !== NULL) {
        return $auth_response;
      }
    }

    if (($method === 'POST' && str_ends_with($path, '/oauth/token'))
      || ($method === 'GET' && str_ends_with($path, '/service-accounts/default/token'))) {
      return $this->json([
        'access_token' => bin2hex(random_bytes(16)),
        'token_type' => 'bearer',
        'expires_in' => 3600,
        'refresh_token' => bin2hex(random_bytes(16)),
        'scope' => 'create',
      ]);
    }

    if (!preg_match('#^(?:/v1)?/organizations/([^/]+)(?:/(.*))?$#', $path, $matches)) {
      throw new \RuntimeException("StatefulApigeeMockResponder: unhandled request {$method} {$path}");
    }

    $org = rawurldecode($matches[1]);
    $subpath = isset($matches[2]) ? rtrim($matches[2], '/') : '';
    $segments = $subpath === '' ? [] : array_map('rawurldecode', explode('/', $subpath));
    $raw_body = (string) $request->getBody();
    $payload = $raw_body !== '' ? (json_decode($raw_body, TRUE) ?? []) : [];

    $apigeex = (bool) $store->get('apigeex', FALSE);
    $data = $store->get('data', $this->emptyData());
    $dirty = FALSE;

    if ($segments === [] && $method === 'GET') {
      return $this->json($this->buildOrganization($org, $apigeex));
    }

    $resource = $segments[0] ?? '';
    $response = match ($resource) {
      'environments' => $this->handleEnvironments($method, $segments),
      'apiproducts' => $this->handleApiProducts($method, $segments, $query, $payload, $data, $dirty),
      'developers' => $this->handleDevelopers($org, $method, $segments, $query, $payload, $data, $dirty),
      'companies' => $this->handleCompanies($org, $method, $segments, $query, $payload, $data, $dirty),
      'appgroups' => $this->handleAppGroups($org, $method, $segments, $query, $payload, $data, $dirty),
      'apps' => $this->handleOrgApps($method, $segments, $query, $data),
      default => NULL,
    };

    if ($response === NULL) {
      throw new \RuntimeException("StatefulApigeeMockResponder: unhandled request {$method} {$path}");
    }

    if ($dirty) {
      $store->set('data', $data);
    }

    return $response;
  }

  /**
   * Validates host and credentials when strict auth checking is configured.
   */
  private function enforceAuthConfig(RequestInterface $request, string $method, string $path, array $auth_config): ?ResponseInterface {
    $host = $request->getUri()->getHost();
    if (str_ends_with($host, '.example.com')) {
      throw new ConnectException("Could not resolve host: {$host}", $request, NULL, ['errno' => CURLE_COULDNT_RESOLVE_HOST]);
    }
    if ($host === 'enterprise.apigee.com' && str_starts_with($path, '/platform/orgname')) {
      return $this->json(['status' => 'ok']);
    }
    $auth_header = $request->getHeaderLine('Authorization');
    if ($method === 'POST' && str_ends_with($path, '/oauth/token')) {
      $expected_client = 'Basic ' . base64_encode('edgecli:edgeclisecret');
      parse_str((string) $request->getBody(), $form);
      if ($auth_header !== $expected_client
        || ($form['username'] ?? '') !== ($auth_config['username'] ?? '')
        || ($form['password'] ?? '') !== ($auth_config['password'] ?? '')) {
        return $this->json([
          'error' => 'unauthorized',
          'error_description' => 'Bad credentials',
        ], 401);
      }
      return NULL;
    }
    if (str_starts_with($auth_header, 'Basic ')) {
      $expected = 'Basic ' . base64_encode(($auth_config['username'] ?? '') . ':' . ($auth_config['password'] ?? ''));
      if ($auth_header !== $expected) {
        return $this->json(['message' => 'Unauthorized'], 401);
      }
    }
    return NULL;
  }

  /**
   * Returns empty storage structure.
   */
  private function emptyData(): array {
    return [
      'apiproducts' => [],
      'developers' => [],
      'developer_apps' => [],
      'companies' => [],
      'company_members' => [],
      'company_apps' => [],
      'appgroups' => [],
      'appgroup_apps' => [],
    ];
  }

  /**
   * Builds an organization payload.
   */
  private function buildOrganization(string $org, bool $apigeex): array {
    if ($apigeex) {
      return [
        'name' => $org,
        'runtimeType' => 'CLOUD',
        'environments' => ['prod', 'test'],
        'properties' => ['property' => []],
      ];
    }
    return [
      'name' => $org,
      'type' => 'paid',
      'environments' => ['prod', 'test'],
      'properties' => ['property' => []],
    ];
  }

  /**
   * Handles /environments and /environments/{env}/stats/{dimension}.
   */
  private function handleEnvironments(string $method, array $segments): ?ResponseInterface {
    if ($method !== 'GET') {
      return NULL;
    }
    if (count($segments) === 1) {
      return $this->json(['prod', 'test']);
    }
    if (count($segments) >= 4 && $segments[2] === 'stats') {
      return $this->json([
        'Response' => [
          'TimeUnit' => [],
          'metaData' => [
            'errors' => [],
            'notices' => [],
          ],
          'resultTruncated' => FALSE,
        ],
      ]);
    }
    return NULL;
  }

  /**
   * Handles /apiproducts endpoints.
   */
  private function handleApiProducts(string $method, array $segments, array $query, array $payload, array &$data, bool &$dirty): ?ResponseInterface {
    if (count($segments) === 1) {
      if ($method === 'GET') {
        $items = $this->sliceByPagination($data['apiproducts'], $query);
        if (($query['expand'] ?? '') === 'true') {
          return $this->json(['apiProduct' => array_values($items)]);
        }
        return $this->json(array_keys($items));
      }
      if ($method === 'POST') {
        $name = $payload['name'] ?? '';
        if ($name === '' || isset($data['apiproducts'][$name])) {
          return $this->error(409, 'keymanagement.service.apiproduct_already_exists', "APIProduct {$name} already exists.");
        }
        $now = $this->nowMs();
        $product = $payload + [
          'name' => $name,
          'displayName' => $payload['displayName'] ?? $name,
          'approvalType' => $payload['approvalType'] ?? 'auto',
          'apiResources' => [],
          'attributes' => [],
          'environments' => [],
          'proxies' => [],
          'scopes' => [],
          'createdAt' => $now,
          'lastModifiedAt' => $now,
        ];
        $data['apiproducts'][$name] = $product;
        $dirty = TRUE;
        return $this->json($product, 201);
      }
      return NULL;
    }

    $name = $segments[1];
    if (count($segments) === 2) {
      if (!isset($data['apiproducts'][$name])) {
        return $this->error(404, 'developer.service.ApiProductDoesNotExist', "APIProduct {$name} does not exist.");
      }
      if ($method === 'GET') {
        return $this->json($data['apiproducts'][$name]);
      }
      if ($method === 'PUT') {
        $existing = $data['apiproducts'][$name];
        $product = array_merge($existing, $payload, [
          'name' => $name,
          'createdAt' => $existing['createdAt'],
          'lastModifiedAt' => $this->nowMs(),
        ]);
        $data['apiproducts'][$name] = $product;
        $dirty = TRUE;
        return $this->json($product);
      }
      if ($method === 'DELETE') {
        $deleted = $data['apiproducts'][$name];
        unset($data['apiproducts'][$name]);
        $dirty = TRUE;
        return $this->json($deleted);
      }
    }

    return NULL;
  }

  /**
   * Handles /developers and nested /developers/{id}/apps endpoints.
   */
  private function handleDevelopers(string $org, string $method, array $segments, array $query, array $payload, array &$data, bool &$dirty): ?ResponseInterface {
    if (count($segments) === 1) {
      if ($method === 'GET') {
        $developers = $data['developers'];
        if (!empty($query['ids'])) {
          $ids = array_flip(explode(',', $query['ids']));
          $developers = array_intersect_key($developers, $ids);
        }
        $developers = $this->sliceByPagination($developers, $query);
        if (($query['expand'] ?? '') === 'true') {
          return $this->json(['developer' => array_values($developers)]);
        }
        return $this->json(array_keys($developers));
      }
      if ($method === 'POST') {
        $email = $payload['email'] ?? '';
        if ($email === '' || isset($data['developers'][$email])) {
          return $this->error(409, 'developer.service.DeveloperAlreadyExists', "Developer with email {$email} already exists.");
        }
        $now = $this->nowMs();
        $developer = $payload + [
          'email' => $email,
          'firstName' => $payload['firstName'] ?? '',
          'lastName' => $payload['lastName'] ?? '',
          'userName' => $payload['userName'] ?? $email,
          'organizationName' => $org,
          'status' => $payload['status'] ?? 'active',
          'apps' => [],
          'companies' => [],
          'attributes' => [],
          'createdAt' => $now,
          'lastModifiedAt' => $now,
        ];
        if (empty($developer['developerId'])) {
          $developer['developerId'] = $this->uuid->generate();
        }
        $developer['organizationName'] = $org;
        $developer['status'] = $developer['status'] ?: 'active';
        $developer['apps'] = is_array($developer['apps']) ? $developer['apps'] : [];
        $developer['companies'] = is_array($developer['companies']) ? $developer['companies'] : [];
        $developer['attributes'] = is_array($developer['attributes']) ? $developer['attributes'] : [];
        $data['developers'][$email] = $developer;
        $data['developer_apps'][$email] = [];
        $dirty = TRUE;
        return $this->json($developer, 201);
      }
      return NULL;
    }

    $email = $this->resolveDeveloperEmail($segments[1], $data);
    if ($email === NULL) {
      return $this->error(404, 'developer.service.DeveloperIdDoesNotExist', "DeveloperId {$segments[1]} does not exist.");
    }

    if (count($segments) === 2) {
      if ($method === 'GET') {
        return $this->json($data['developers'][$email]);
      }
      if ($method === 'PUT') {
        $existing = $data['developers'][$email];
        $developer = array_merge($existing, $payload, [
          'developerId' => $existing['developerId'],
          'organizationName' => $org,
          'apps' => array_keys($data['developer_apps'][$email] ?? []),
          'companies' => $existing['companies'],
          'createdAt' => $existing['createdAt'],
          'lastModifiedAt' => $this->nowMs(),
        ]);
        $new_email = $developer['email'];
        if ($new_email !== $email) {
          unset($data['developers'][$email]);
          $data['developer_apps'][$new_email] = $data['developer_apps'][$email] ?? [];
          unset($data['developer_apps'][$email]);
        }
        $data['developers'][$new_email] = $developer;
        $dirty = TRUE;
        return $this->json($developer);
      }
      if ($method === 'POST' && isset($query['action'])) {
        $data['developers'][$email]['status'] = $query['action'];
        $data['developers'][$email]['lastModifiedAt'] = $this->nowMs();
        $dirty = TRUE;
        return new Response(204);
      }
      if ($method === 'DELETE') {
        $deleted = $data['developers'][$email];
        unset($data['developers'][$email], $data['developer_apps'][$email]);
        foreach ($data['company_members'] as $company => &$members) {
          unset($members[$email]);
        }
        unset($members);
        $this->removeDeveloperFromAppGroups($email, $data);
        $dirty = TRUE;
        return $this->json($deleted);
      }
      return NULL;
    }

    if ($segments[2] === 'attributes') {
      return $this->handleAttributes($method, array_slice($segments, 3), $payload, $data['developers'][$email], $dirty);
    }

    if ($segments[2] === 'apps') {
      $developer_id = $data['developers'][$email]['developerId'];
      $data['developer_apps'][$email] = $data['developer_apps'][$email] ?? [];
      $response = $this->handleOwnerApps(
        'developerId',
        $developer_id,
        'app',
        $method,
        array_slice($segments, 3),
        $query,
        $payload,
        $data['developer_apps'][$email],
        $dirty
      );
      if ($dirty) {
        $data['developers'][$email]['apps'] = array_keys($data['developer_apps'][$email]);
      }
      return $response;
    }

    return NULL;
  }

  /**
   * Handles /companies, company membership, and company app endpoints.
   */
  private function handleCompanies(string $org, string $method, array $segments, array $query, array $payload, array &$data, bool &$dirty): ?ResponseInterface {
    if (count($segments) === 1) {
      if ($method === 'GET') {
        $items = $this->sliceByPagination($data['companies'], $query);
        if (($query['expand'] ?? '') === 'true') {
          return $this->json(['company' => array_values($items)]);
        }
        return $this->json(array_keys($items));
      }
      if ($method === 'POST') {
        $name = $payload['name'] ?? '';
        if ($name === '' || isset($data['companies'][$name])) {
          return $this->error(409, 'developer.service.CompanyAlreadyExists', "Company {$name} already exists.");
        }
        $now = $this->nowMs();
        $company = $payload + [
          'name' => $name,
          'displayName' => $payload['displayName'] ?? $name,
          'organization' => $org,
          'status' => $payload['status'] ?? 'active',
          'apps' => [],
          'attributes' => [],
          'createdAt' => $now,
          'lastModifiedAt' => $now,
        ];
        $data['companies'][$name] = $company;
        $data['company_members'][$name] = [];
        $data['company_apps'][$name] = [];
        $dirty = TRUE;
        return $this->json($company, 201);
      }
      return NULL;
    }

    $name = $segments[1];
    if (!isset($data['companies'][$name])) {
      return $this->error(404, 'developer.service.CompanyDoesNotExist', "Company {$name} does not exist.");
    }

    if (count($segments) === 2) {
      if ($method === 'GET') {
        return $this->json($data['companies'][$name]);
      }
      if ($method === 'PUT') {
        $existing = $data['companies'][$name];
        $company = array_merge($existing, $payload, [
          'name' => $name,
          'organization' => $org,
          'apps' => array_keys($data['company_apps'][$name] ?? []),
          'createdAt' => $existing['createdAt'],
          'lastModifiedAt' => $this->nowMs(),
        ]);
        $data['companies'][$name] = $company;
        $dirty = TRUE;
        return $this->json($company);
      }
      if ($method === 'POST' && isset($query['action'])) {
        $data['companies'][$name]['status'] = $query['action'];
        $data['companies'][$name]['lastModifiedAt'] = $this->nowMs();
        $dirty = TRUE;
        return new Response(204);
      }
      if ($method === 'DELETE') {
        $deleted = $data['companies'][$name];
        unset($data['companies'][$name], $data['company_members'][$name], $data['company_apps'][$name]);
        foreach ($data['developers'] as &$developer) {
          $developer['companies'] = array_values(array_diff($developer['companies'], [$name]));
        }
        unset($developer);
        $dirty = TRUE;
        return $this->json($deleted);
      }
      return NULL;
    }

    if ($segments[2] === 'developers') {
      return $this->handleCompanyMembers($name, $method, array_slice($segments, 3), $payload, $data, $dirty);
    }

    if ($segments[2] === 'attributes') {
      return $this->handleAttributes($method, array_slice($segments, 3), $payload, $data['companies'][$name], $dirty);
    }

    if ($segments[2] === 'apps') {
      $data['company_apps'][$name] = $data['company_apps'][$name] ?? [];
      $response = $this->handleOwnerApps(
        'companyName',
        $name,
        'app',
        $method,
        array_slice($segments, 3),
        $query,
        $payload,
        $data['company_apps'][$name],
        $dirty
      );
      if ($dirty) {
        $data['companies'][$name]['apps'] = array_keys($data['company_apps'][$name]);
      }
      return $response;
    }

    return NULL;
  }

  /**
   * Handles /companies/{company}/developers membership endpoints.
   */
  private function handleCompanyMembers(string $company, string $method, array $rest, array $payload, array &$data, bool &$dirty): ?ResponseInterface {
    $data['company_members'][$company] = $data['company_members'][$company] ?? [];
    if ($rest === [] && $method === 'GET') {
      $list = [];
      foreach ($data['company_members'][$company] as $email => $role) {
        $entry = ['email' => $email];
        if ($role !== NULL && $role !== '') {
          $entry['role'] = $role;
        }
        $list[] = $entry;
      }
      return $this->json(['developer' => $list]);
    }
    if ($rest === [] && $method === 'POST') {
      foreach ($payload['developer'] ?? [] as $entry) {
        $email = $entry['email'] ?? '';
        if ($email === '') {
          continue;
        }
        $data['company_members'][$company][$email] = $entry['role'] ?? NULL;
        if (isset($data['developers'][$email]) && !in_array($company, $data['developers'][$email]['companies'], TRUE)) {
          $data['developers'][$email]['companies'][] = $company;
        }
      }
      $dirty = TRUE;
      return $this->handleCompanyMembers($company, 'GET', [], [], $data, $dirty);
    }
    if (count($rest) === 1 && $method === 'DELETE') {
      $email = $rest[0];
      unset($data['company_members'][$company][$email]);
      if (isset($data['developers'][$email])) {
        $data['developers'][$email]['companies'] = array_values(array_diff($data['developers'][$email]['companies'], [$company]));
      }
      $dirty = TRUE;
      return new Response(204);
    }
    return NULL;
  }

  /**
   * Handles Apigee X /appgroups and /appgroups/{name}/apps endpoints.
   */
  private function handleAppGroups(string $org, string $method, array $segments, array $query, array $payload, array &$data, bool &$dirty): ?ResponseInterface {
    if (count($segments) === 1) {
      if ($method === 'GET') {
        $items = $this->sliceByPagination($data['appgroups'], $query);
        return $this->json(['appGroups' => array_values($items)]);
      }
      if ($method === 'POST') {
        $name = $payload['name'] ?? '';
        if ($name === '' || isset($data['appgroups'][$name])) {
          return $this->error(409, 'developer.service.AppGroupAlreadyExists', "AppGroup {$name} already exists.");
        }
        $now = $this->nowMs();
        $appgroup = $payload + [
          'name' => $name,
          'displayName' => $payload['displayName'] ?? $name,
          'organization' => $org,
          'status' => $payload['status'] ?? 'active',
          'attributes' => [],
          'createdAt' => $now,
          'lastModifiedAt' => $now,
        ];
        $data['appgroups'][$name] = $appgroup;
        $data['appgroup_apps'][$name] = [];
        $dirty = TRUE;
        return $this->json($appgroup, 201);
      }
      return NULL;
    }

    $name = $segments[1];
    if (!isset($data['appgroups'][$name])) {
      return $this->error(404, 'developer.service.AppGroupDoesNotExist', "AppGroup {$name} does not exist.");
    }

    if (count($segments) === 2) {
      if ($method === 'GET') {
        return $this->json($data['appgroups'][$name]);
      }
      if ($method === 'PUT') {
        $existing = $data['appgroups'][$name];
        $appgroup = array_merge($existing, $payload, [
          'name' => $name,
          'organization' => $org,
          'createdAt' => $existing['createdAt'],
          'lastModifiedAt' => $this->nowMs(),
        ]);
        $data['appgroups'][$name] = $appgroup;
        $dirty = TRUE;
        return $this->json($appgroup);
      }
      if ($method === 'POST' && isset($query['action'])) {
        $data['appgroups'][$name]['status'] = $query['action'];
        $data['appgroups'][$name]['lastModifiedAt'] = $this->nowMs();
        $dirty = TRUE;
        return new Response(204);
      }
      if ($method === 'DELETE') {
        $deleted = $data['appgroups'][$name];
        unset($data['appgroups'][$name], $data['appgroup_apps'][$name]);
        $dirty = TRUE;
        return $this->json($deleted);
      }
      return NULL;
    }

    if ($segments[2] === 'attributes') {
      return $this->handleAttributes($method, array_slice($segments, 3), $payload, $data['appgroups'][$name], $dirty);
    }

    if ($segments[2] === 'apps') {
      $data['appgroup_apps'][$name] = $data['appgroup_apps'][$name] ?? [];
      return $this->handleOwnerApps(
        'appGroup',
        $name,
        'appGroupApps',
        $method,
        array_slice($segments, 3),
        $query,
        $payload,
        $data['appgroup_apps'][$name],
        $dirty
      );
    }

    return NULL;
  }

  /**
   * Handles organization-level /apps and /apps/{appId} lookups.
   */
  private function handleOrgApps(string $method, array $segments, array $query, array $data): ?ResponseInterface {
    if ($method !== 'GET') {
      return NULL;
    }
    $all = [];
    $apptype = $query['apptype'] ?? '';
    if ($apptype === '' || $apptype === 'developer') {
      foreach ($data['developer_apps'] as $apps) {
        foreach ($apps as $app) {
          $all[$app['appId']] = $app;
        }
      }
    }
    if ($apptype === '' || $apptype === 'company') {
      foreach ($data['company_apps'] as $apps) {
        foreach ($apps as $app) {
          $all[$app['appId']] = $app;
        }
      }
      foreach ($data['appgroup_apps'] as $apps) {
        foreach ($apps as $app) {
          $all[$app['appId']] = $app;
        }
      }
    }

    if (count($segments) === 1) {
      $items = $this->sliceByPagination($all, $query);
      if (($query['expand'] ?? '') === 'true') {
        return $this->json(['app' => array_values($items)]);
      }
      return $this->json(array_keys($items));
    }

    if (count($segments) === 2) {
      $app_id = $segments[1];
      if (!isset($all[$app_id])) {
        return $this->error(404, 'developer.service.AppDoesNotExist', "App {$app_id} does not exist.");
      }
      return $this->json($all[$app_id]);
    }

    return NULL;
  }

  /**
   * Handles /{ownerType}/{owner}/apps and nested credential endpoints.
   */
  private function handleOwnerApps(string $owner_field, string $owner_value, string $list_key, string $method, array $rest, array $query, array $payload, array &$apps, bool &$dirty): ?ResponseInterface {
    if ($rest === []) {
      if ($method === 'GET') {
        $items = $this->sliceByPagination($apps, $query);
        if ($list_key === 'appGroupApps') {
          return $this->json([$list_key => array_values($items)]);
        }
        if (($query['expand'] ?? '') === 'true') {
          return $this->json([$list_key => array_values($items)]);
        }
        return $this->json(array_keys($items));
      }
      if ($method === 'POST') {
        $name = $payload['name'] ?? '';
        if ($name === '' || isset($apps[$name])) {
          return $this->error(409, 'developer.service.AppAlreadyExists', "App {$name} already exists.");
        }
        $now = $this->nowMs();
        $credential = $this->buildCredential($payload, $now);
        unset($payload['apiProducts'], $payload['keyExpiresIn']);
        $app = $payload + [
          'name' => $name,
          $owner_field => $owner_value,
          'status' => $payload['status'] ?? 'approved',
          'callbackUrl' => $payload['callbackUrl'] ?? '',
          'attributes' => [],
          'scopes' => [],
          'createdAt' => $now,
          'lastModifiedAt' => $now,
        ];
        if (empty($app['appId'])) {
          $app['appId'] = $this->uuid->generate();
        }
        $app[$owner_field] = $owner_value;
        $app['status'] = $app['status'] ?: 'approved';
        if (empty($app['credentials'])) {
          $app['credentials'] = [$credential];
        }
        $app['attributes'] = is_array($app['attributes']) ? $app['attributes'] : [];
        $app['scopes'] = is_array($app['scopes']) ? $app['scopes'] : [];
        $apps[$name] = $app;
        $dirty = TRUE;
        return $this->json($app, 201);
      }
      return NULL;
    }

    $app_name = $rest[0];
    if (!isset($apps[$app_name])) {
      return $this->error(404, 'developer.service.AppDoesNotExist', "App {$app_name} does not exist.");
    }

    if (count($rest) === 1) {
      if ($method === 'GET') {
        return $this->json($apps[$app_name]);
      }
      if ($method === 'PUT') {
        $existing = $apps[$app_name];
        $now = $this->nowMs();
        // AppCredentialController::generate() issues a PUT containing
        // keyExpiresIn (without an entity name) and reads reset(credentials).
        if (array_key_exists('keyExpiresIn', $payload) && !array_key_exists('name', $payload)) {
          $credential = $this->buildCredential($payload, $now);
          array_unshift($existing['credentials'], $credential);
          if (array_key_exists('attributes', $payload)) {
            $existing['attributes'] = $payload['attributes'];
          }
          if (array_key_exists('callbackUrl', $payload)) {
            $existing['callbackUrl'] = $payload['callbackUrl'];
          }
          if (array_key_exists('scopes', $payload)) {
            $existing['scopes'] = $payload['scopes'];
          }
          $existing['lastModifiedAt'] = $now;
          $apps[$app_name] = $existing;
          $dirty = TRUE;
          return $this->json($existing);
        }
        $app = array_merge($existing, $payload, [
          'appId' => $existing['appId'],
          'name' => $app_name,
          $owner_field => $owner_value,
          'credentials' => $existing['credentials'],
          'createdAt' => $existing['createdAt'],
          'lastModifiedAt' => $now,
        ]);
        $apps[$app_name] = $app;
        $dirty = TRUE;
        return $this->json($app);
      }
      if ($method === 'POST' && isset($query['action'])) {
        $apps[$app_name]['status'] = $query['action'] === 'approve' ? 'approved' : ($query['action'] === 'revoke' ? 'revoked' : $query['action']);
        $apps[$app_name]['lastModifiedAt'] = $this->nowMs();
        $dirty = TRUE;
        return new Response(204);
      }
      if ($method === 'DELETE') {
        $deleted = $apps[$app_name];
        unset($apps[$app_name]);
        $dirty = TRUE;
        return $this->json($deleted);
      }
      return NULL;
    }

    if ($rest[1] === 'attributes') {
      return $this->handleAttributes($method, array_slice($rest, 2), $payload, $apps[$app_name], $dirty);
    }

    if ($rest[1] === 'keys') {
      return $this->handleCredentials($method, array_slice($rest, 2), $query, $payload, $apps[$app_name], $dirty);
    }

    return NULL;
  }

  /**
   * Handles .../apps/{app}/keys endpoints.
   */
  private function handleCredentials(string $method, array $rest, array $query, array $payload, array &$app, bool &$dirty): ?ResponseInterface {
    if (count($rest) === 1 && $rest[0] === 'create' && $method === 'POST') {
      $now = $this->nowMs();
      $credential = $this->buildCredential($payload, $now);
      $app['credentials'][] = $credential;
      $app['lastModifiedAt'] = $now;
      $dirty = TRUE;
      return $this->json($credential, 201);
    }

    if (empty($rest)) {
      return NULL;
    }

    $consumer_key = $rest[0];
    $index = NULL;
    foreach ($app['credentials'] as $i => $cred) {
      if (($cred['consumerKey'] ?? '') === $consumer_key) {
        $index = $i;
        break;
      }
    }
    if ($index === NULL) {
      return $this->error(404, 'keymanagement.service.InvalidClientIdForGivenResource', "Invalid clientId {$consumer_key}.");
    }

    if (count($rest) === 1) {
      if ($method === 'GET') {
        return $this->json($app['credentials'][$index]);
      }
      if ($method === 'POST' && isset($query['action'])) {
        $app['credentials'][$index]['status'] = $query['action'] === 'approve' ? 'approved' : ($query['action'] === 'revoke' ? 'revoked' : $query['action']);
        $dirty = TRUE;
        return new Response(204);
      }
      if ($method === 'POST') {
        $existing_products = [];
        foreach ($app['credentials'][$index]['apiProducts'] as $item) {
          $existing_products[$item['apiproduct']] = $item;
        }
        foreach ($payload['apiProducts'] ?? [] as $product_name) {
          $pname = is_array($product_name) ? ($product_name['apiproduct'] ?? '') : $product_name;
          if ($pname !== '') {
            $existing_products[$pname] = [
              'apiproduct' => $pname,
              'status' => 'approved',
            ];
          }
        }
        $app['credentials'][$index]['apiProducts'] = array_values($existing_products);
        if (array_key_exists('attributes', $payload)) {
          $app['credentials'][$index]['attributes'] = $payload['attributes'];
        }
        $dirty = TRUE;
        return $this->json($app['credentials'][$index]);
      }
      if ($method === 'PUT') {
        if (array_key_exists('scopes', $payload)) {
          $app['credentials'][$index]['scopes'] = $payload['scopes'];
        }
        if (array_key_exists('attributes', $payload)) {
          $app['credentials'][$index]['attributes'] = $payload['attributes'];
        }
        $dirty = TRUE;
        return $this->json($app['credentials'][$index]);
      }
      if ($method === 'DELETE') {
        $deleted = $app['credentials'][$index];
        array_splice($app['credentials'], $index, 1);
        $dirty = TRUE;
        return $this->json($deleted);
      }
      return NULL;
    }

    if (count($rest) === 2 && $rest[1] === 'attributes') {
      return $this->handleAttributes($method, [], $payload, $app['credentials'][$index], $dirty);
    }

    if (count($rest) === 3 && $rest[1] === 'apiproducts') {
      $product_name = $rest[2];
      if ($method === 'POST' && isset($query['action'])) {
        $status = $query['action'] === 'approve' ? 'approved' : ($query['action'] === 'revoke' ? 'revoked' : $query['action']);
        foreach ($app['credentials'][$index]['apiProducts'] as &$item) {
          if ($item['apiproduct'] === $product_name) {
            $item['status'] = $status;
          }
        }
        unset($item);
        $dirty = TRUE;
        return new Response(204);
      }
      if ($method === 'DELETE') {
        $app['credentials'][$index]['apiProducts'] = array_values(array_filter(
          $app['credentials'][$index]['apiProducts'],
          static fn(array $item): bool => $item['apiproduct'] !== $product_name
        ));
        $dirty = TRUE;
        return $this->json($app['credentials'][$index]);
      }
    }

    return NULL;
  }

  /**
   * Handles .../attributes and .../attributes/{name} sub-resources.
   */
  private function handleAttributes(string $method, array $rest, array $payload, array &$entity, bool &$dirty): ?ResponseInterface {
    $attributes = [];
    foreach ($entity['attributes'] ?? [] as $attr) {
      if (isset($attr['name'])) {
        $attributes[$attr['name']] = $attr['value'] ?? '';
      }
    }

    if ($rest === []) {
      if ($method === 'GET') {
        return $this->json(['attribute' => $entity['attributes'] ?? []]);
      }
      if ($method === 'POST') {
        $list = $payload['attribute'] ?? [];
        $entity['attributes'] = $list;
        $dirty = TRUE;
        return $this->json(['attribute' => $list]);
      }
      return NULL;
    }

    if (count($rest) === 1) {
      $attr_name = $rest[0];
      if ($method === 'GET') {
        if (!array_key_exists($attr_name, $attributes)) {
          return $this->error(404, 'keymanagement.service.AttributeDoesNotExist', "Attribute {$attr_name} does not exist.");
        }
        return $this->json(['name' => $attr_name, 'value' => $attributes[$attr_name]]);
      }
      if ($method === 'POST') {
        $value = $payload['value'] ?? '';
        $attributes[$attr_name] = $value;
        $entity['attributes'] = $this->packAttributes($attributes);
        $dirty = TRUE;
        return $this->json(['name' => $attr_name, 'value' => $value]);
      }
      if ($method === 'DELETE') {
        $value = $attributes[$attr_name] ?? '';
        unset($attributes[$attr_name]);
        $entity['attributes'] = $this->packAttributes($attributes);
        $dirty = TRUE;
        return $this->json(['name' => $attr_name, 'value' => $value]);
      }
    }

    return NULL;
  }

  /**
   * Packs an associative attribute map into Apigee name/value objects.
   */
  private function packAttributes(array $attributes): array {
    $packed = [];
    foreach ($attributes as $name => $value) {
      $packed[] = ['name' => $name, 'value' => $value];
    }
    return $packed;
  }

  /**
   * Builds a mock app credential array.
   */
  private function buildCredential(array $payload, int $now): array {
    $raw_expiry = $payload['keyExpiresIn'] ?? $payload['expiresIn'] ?? -1;
    $expires_in = (int) $raw_expiry;
    $expires_at = $expires_in > 0 ? $now + $expires_in : -1;
    $api_products = [];
    foreach ($payload['apiProducts'] ?? [] as $product_name) {
      $pname = is_array($product_name) ? ($product_name['apiproduct'] ?? '') : $product_name;
      if ($pname !== '') {
        $api_products[] = [
          'apiproduct' => $pname,
          'status' => 'approved',
        ];
      }
    }
    return [
      'consumerKey' => $payload['consumerKey'] ?? bin2hex(random_bytes(16)),
      'consumerSecret' => $payload['consumerSecret'] ?? bin2hex(random_bytes(8)),
      'issuedAt' => $now,
      'expiresAt' => $expires_at,
      'status' => $payload['status'] ?? 'approved',
      'apiProducts' => $api_products,
      'attributes' => $payload['attributes'] ?? [],
      'scopes' => $payload['scopes'] ?? [],
    ];
  }

  /**
   * Resolves a developer email from either email address or UUID.
   */
  private function resolveDeveloperEmail(string $identifier, array $data): ?string {
    if (isset($data['developers'][$identifier])) {
      return $identifier;
    }
    foreach ($data['developers'] as $email => $developer) {
      if (($developer['developerId'] ?? '') === $identifier) {
        return $email;
      }
    }
    return NULL;
  }

  /**
   * Removes a deleted developer from stored Apigee X AppGroup memberships.
   */
  private function removeDeveloperFromAppGroups(string $email, array &$data): void {
    foreach ($data['appgroups'] as &$appgroup) {
      foreach ($appgroup['attributes'] ?? [] as &$attr) {
        if (($attr['name'] ?? '') !== '__apigee_reserved__developer_details') {
          continue;
        }
        $members = json_decode((string) ($attr['value'] ?? '[]'), TRUE);
        if (!is_array($members)) {
          continue;
        }
        $filtered = array_values(array_filter(
          $members,
          static fn(array $entry): bool => ($entry['developer'] ?? '') !== $email
        ));
        $attr['value'] = json_encode($filtered);
      }
      unset($attr);
    }
    unset($appgroup);
  }

  /**
   * Applies startKey / count (or rows) pagination on keyed entity maps.
   */
  private function sliceByPagination(array $items, array $query): array {
    ksort($items);
    if (!empty($query['startKey'])) {
      $start_key = $query['startKey'];
      $keys = array_keys($items);
      $offset = 0;
      foreach ($keys as $i => $key) {
        if ((string) $key >= (string) $start_key) {
          $offset = $i;
          break;
        }
        $offset = count($keys);
      }
      $items = array_slice($items, $offset, NULL, TRUE);
    }
    $limit = $query['count'] ?? $query['rows'] ?? $query['pageSize'] ?? NULL;
    if ($limit !== NULL && is_numeric($limit)) {
      $items = array_slice($items, 0, (int) $limit, TRUE);
    }
    return $items;
  }

  /**
   * Returns current Unix timestamp in milliseconds.
   */
  private function nowMs(): int {
    return (int) round(microtime(TRUE) * 1000);
  }

  /**
   * Builds a JSON PSR-7 response.
   */
  private function json(array $body, int $status = 200): ResponseInterface {
    return new Response($status, self::JSON_HEADERS, json_encode($body));
  }

  /**
   * Builds an Apigee-shaped JSON error response.
   */
  private function error(int $status, string $code, string $message): ResponseInterface {
    return $this->json([
      'code' => $code,
      'message' => $message,
      'contexts' => [],
    ], $status);
  }

}
