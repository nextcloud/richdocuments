<?php

declare(strict_types = 1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Hook\AfterScenario;
use Behat\Hook\BeforeScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use GuzzleHttp\Client;
use JuliusHaertl\NextcloudBehat\Context\ServerContext;
use PHPUnit\Framework\Assert;

class SettingsContext implements Context {
	private const string ESIGNATURE_CLIENT_ID = 'behat-client-id';
	private const string ESIGNATURE_SECRET = 'behat-secret';

	/** @var ServerContext */
	private $serverContext;

	/** @var WopiContext */
	private $wopiContext;

	private ?Client $http = null;

	/** @var Psr\Http\Message\ResponseInterface */
	private $httpResponse;

	private bool $adminSettingsChanged = false;

	public function __construct() {

	}

	#[BeforeScenario]
	public function gatherContexts(BeforeScenarioScope $scope): void {
		$this->serverContext = $scope->getEnvironment()->getContext(ServerContext::class);
		$this->wopiContext = $scope->getEnvironment()->getContext(WopiContext::class);

		$this->http = new GuzzleHttp\Client([
			'base_uri' => $this->serverContext->getBaseUrl() . 'index.php/apps/richdocuments/',
			'http_errors' => false,
		]);
	}

	#[AfterScenario]
	public function cleanup(): void {
		$this->httpResponse = null;

		if ($this->adminSettingsChanged) {
			$this->adminSettingsChanged = false;
			$this->setAdminSettings([
				'esignature_client_id' => '',
				'esignature_secret' => '',
				'wopi_allowlist' => '',
			]);
		}
	}

	#[When('a user uploads a system configuration file')]
	public function userUploadsSystemConfigFile(): void {
		$this->serverContext->actingAsUser('user1');

		$settingsAccessToken = $this->getSettingsAccessToken('user');
		$postOptions = [
			'query' => [
				'access_token' => $settingsAccessToken,
				'fileId' => '/settings/systemconfig/wordbook/poc.dic',
			],
			'body' => 'fake dictionary',
		];

		$options = array_merge($this->serverContext->getWebOptions(), $postOptions);

		$this->httpResponse = $this->http->post('wopi/settings/upload', $options);
	}

	#[When('an admin uploads a system configuration file')]
	public function adminUploadsSystemConfigFile(): void {
		$this->serverContext->actAsAdmin(function (): void {
			$settingsAccessToken = $this->getSettingsAccessToken('admin');
			$postOptions = [
				'query' => [
					'access_token' => $settingsAccessToken,
					'fileId' => '/settings/systemconfig/wordbook/poc.dic',
				],
				'body' => 'fake dictionary',
			];

			$options = array_merge($this->serverContext->getWebOptions(), $postOptions);

			$this->httpResponse = $this->http->post('wopi/settings/upload', $options);
		});
	}

	#[When('a user deletes a system configuration file')]
	public function userDeletesSystemConfigFile(): void {
		$this->serverContext->actingAsUser('user1');

		$settingsAccessToken = $this->getSettingsAccessToken('user');
		$deleteOptions = [
			'query' => [
				'access_token' => $settingsAccessToken,
				'fileId' => '/settings/systemconfig/wordbook/poc.dic',
			],
		];

		$options = array_merge($this->serverContext->getWebOptions(), $deleteOptions);

		$this->httpResponse = $this->http->delete('wopi/settings', $options);
	}

	#[When('an admin deletes a system configuration file')]
	public function adminDeletesSystemConfigFile(): void {
		$this->serverContext->actAsAdmin(function (): void {
			$settingsAccessToken = $this->getSettingsAccessToken('admin');
			$deleteOptions = [
				'query' => [
					'access_token' => $settingsAccessToken,
					'fileId' => '/settings/systemconfig/wordbook/poc.dic',
				],
			];

			$options = array_merge($this->serverContext->getWebOptions(), $deleteOptions);

			$this->httpResponse = $this->http->delete('wopi/settings', $options);
		});
	}

	#[When('the admin settings are requested by a user')]
	public function userRequestAdminSettings(): void {
		$this->serverContext->actingAsUser('user1');

		$options = $this->serverContext->getWebOptions();
		$this->httpResponse = $this->http->get('ajax/settings.php', $options);
	}

	#[When('the admin settings are requested by an admin')]
	public function adminRequestAdminSettings(): void {
		$this->serverContext->actAsAdmin(function (): void {
			$options = $this->serverContext->getWebOptions();
			$this->httpResponse = $this->http->get('ajax/settings.php', $options);
		});
	}

	#[When('user :user uploads a user configuration file')]
	public function userUploadsUserConfigFile(string $user): void {
		$this->serverContext->actingAsUser($user);

		$settingsAccessToken = $this->getSettingsAccessToken('user');
		$postOptions = [
			'query' => [
				'access_token' => $settingsAccessToken,
				'fileId' => '/settings/userconfig/wordbook/poc.dic',
			],
			'body' => 'fake dictionary',
		];

		$options = array_merge($this->serverContext->getWebOptions(), $postOptions);
		$this->http->post('wopi/settings/upload', $options);
	}

	#[When('user :user requests their own user configuration file')]
	public function userRequestsOwnUserConfigFile(string $user): void {
		$this->serverContext->actingAsUser($user);

		$token = $this->getSettingsAccessToken('user');
		$this->httpResponse = $this->http->get(
			"settings/userconfig/$token/wordbook/poc.dic",
			$this->serverContext->getWebOptions()
		);
	}

	#[When('the guest uses the share token to request the user configuration file')]
	public function guestRequestsUserConfigFileWithShareToken(): void {
		$guestToken = $this->wopiContext->getWopiToken();

		$this->httpResponse = $this->http->get(
			"settings/userconfig/$guestToken/wordbook/poc.dic"
		);
	}

	#[Then('the admin settings are forbidden')]
	public function adminSettingsRequestForbidden(): void {
		Assert::assertEquals(403, $this->httpResponse->getStatusCode());

		Assert::assertJsonStringEqualsJsonString(
			'{"message":"Logged in account must be an admin"}',
			$this->httpResponse->getBody()->getContents(),
		);
	}

	#[Then('the admin settings are returned')]
	public function adminSettingsRequestReturned(): void {
		Assert::assertEquals(200, $this->httpResponse->getStatusCode());
		Assert::assertJsonStringNotEqualsJsonString(
			'{}',
			$this->httpResponse->getBody()->getContents(),
		);
	}

	#[Then('the system configuration upload is forbidden')]
	public function systemConfigUploadForbidden(): void {
		Assert::assertEquals(403, $this->httpResponse->getStatusCode());
	}

	#[Then('the system configuration upload is allowed')]
	public function systemConfigUploadAllowed(): void {
		Assert::assertEquals(200, $this->httpResponse->getStatusCode());
	}

	#[Then('the system configuration deletion is forbidden')]
	public function systemConfigDeletionForbidden(): void {
		Assert::assertEquals(403, $this->httpResponse->getStatusCode());
	}

	#[Then('the system configuration deletion is allowed')]
	public function systemConfigDeletionAllowed(): void {
		Assert::assertEquals(200, $this->httpResponse->getStatusCode());
	}

	#[Then('the user configuration file is returned')]
	public function userConfigFileRequestIsSuccessful(): void {
		Assert::assertEquals(200, $this->httpResponse->getStatusCode());
	}

	#[Then('the user configuration file is forbidden')]
	public function userConfigFileAccessIsForbidden(): void {
		Assert::assertEquals(403, $this->httpResponse->getStatusCode());
	}

	#[Given('electronic signature credentials are configured')]
	public function eSignatureCredentialsAreConfigured(): void {
		$this->adminSettingsChanged = true;
		$this->setAdminSettings([
			'esignature_client_id' => self::ESIGNATURE_CLIENT_ID,
			'esignature_secret' => self::ESIGNATURE_SECRET,
		]);
	}

	#[Given('the WOPI allow list matches any address')]
	public function wopiAllowListMatchesAnyAddress(): void {
		$this->adminSettingsChanged = true;
		$this->setAdminSettings([
			'wopi_allowlist' => '0.0.0.0/0,::/0',
		]);
	}

	private function setAdminSettings(array $settings): void {
		$this->serverContext->actAsAdmin(function () use ($settings): void {
			// Refresh the admin session, as the request token is shared between users
			$this->serverContext->usingWebAsUser('admin');

			$options = array_merge($this->serverContext->getWebOptions(), ['json' => $settings]);
			$this->httpResponse = $this->http->post('ajax/admin.php', $options);
			Assert::assertEquals(200, $this->httpResponse->getStatusCode());
		});
	}

	private function getSettingsAccessToken(string $type) {
		$options = $this->serverContext->getWebOptions();

		$response = $this->http->get("settings/generateToken/$type", $options);
		$responseBody = $response->getBody()->getContents();
		$responseJson = json_decode($responseBody, true);

		return $responseJson['token'];
	}
}
