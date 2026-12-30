<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Gherkin\Node\TableNode;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Utils;
use JuliusHaertl\NextcloudBehat\Context\FilesContext;
use JuliusHaertl\NextcloudBehat\Context\ServerContext;
use JuliusHaertl\NextcloudBehat\Context\SharingContext;
use PHPUnit\Framework\Assert;

class WopiContext implements Context {
	/** Headers a script on the editor page cannot remove from its own fetch. */
	private const array SCRIPT_FETCH_HEADERS = [
		'Sec-Fetch-Site' => 'same-origin',
		'Sec-Fetch-Mode' => 'cors',
		'Sec-Fetch-Dest' => 'empty',
	];

	/** Headers a browser sends for a URL the user opened themselves. */
	private const array NAVIGATION_HEADERS = [
		'Sec-Fetch-Site' => 'none',
		'Sec-Fetch-Mode' => 'navigate',
		'Sec-Fetch-Dest' => 'document',
	];

	/** @var ServerContext */
	private $serverContext;
	/** @var FilesContext */
	private $filesContext;
	/** @var SharingContext */
	private $sharingContext;

	private $downloadedFile;
	private $response;
	private $currentServer;
	private $fileId;
	private array $fileIds = [];
	private $wopiToken;
	private $checkFileInfoResult;
	private array $namedFileIds = [];
	private ?array $linkAccessResult = null;

	public function __construct() {
		$this->downloadedFile = tempnam(sys_get_temp_dir(), 'downloadedFile');
	}

	/** @BeforeScenario */
	public function gatherContexts(BeforeScenarioScope $scope): void {
		$environment = $scope->getEnvironment();
		$this->serverContext = $environment->getContext(ServerContext::class);
		$this->filesContext = $environment->getContext(FilesContext::class);
		$this->sharingContext = $environment->getContext(SharingContext::class);
	}

	public function getWopiEndpointBaseUrl() {
		if ($this->currentServer) {
			return $this->currentServer;
		}
		return $this->serverContext->getBaseUrl();
	}

	public function getWopiToken() {
		return $this->wopiToken;
	}

	public function setWopiParameters($server, $fileId, $accessToken): void {
		$this->currentServer = $server;
		$this->fileId = $fileId;
		$this->wopiToken = $accessToken;
		$this->fileIds[] = $fileId;
	}

	/**
	 * @Then Collabora fetches checkFileInfo
	 */
	public function collaboraFetchesCheckfileinfo(): void {
		$client = new Client();
		$options = [];
		$this->response = $client->get($this->getWopiEndpointBaseUrl() . 'index.php/apps/richdocuments/wopi/files/' . $this->fileId . '?access_token=' . $this->wopiToken, $options);
		$this->checkFileInfoResult = json_decode($this->response->getBody()->getContents(), true);
	}

	/**
	 * @Then /^Collabora saved the file with the content of "([^"]*)"$/
	 */
	public function collaboraPuts($source): void {
		$file = Utils::streamFor(fopen($source, 'r'));
		$client = new Client();
		$options = [
			'body' => $file,
			'headers' => [
				'X-COOL-WOPI-Timestamp' => $this->checkFileInfoResult['LastModifiedTime']
			]
		];
		try {
			$this->response = $client->post($this->getWopiEndpointBaseUrl() . 'index.php/apps/richdocuments/wopi/files/' . $this->fileId . '/contents?access_token=' . $this->wopiToken, $options);
		} catch (\GuzzleHttp\Exception\ClientException $e) {
			$this->response = $e->getResponse();
		}
	}

	/**
	 * @Then /^Create new document as guest with file name "([^"]*)"$/
	 */
	public function createDocumentAsGuest(string $name): void {
		$client = new Client();
		$options = [
			'body' => json_encode([
				'directoryPath' => '/',
				'fileName' => $name,
				'mimeType' => 'application/vnd.oasis.opendocument.text',
				'shareToken' => $this->sharingContext->getLastShareData()['token'],
				'templateId' => 0,
			]),
			'headers' => [
				'Content-Type' => 'application/json',
				'OCS-ApiRequest' => 'true'
			],
		];

		try {
			$this->response = $client->post($this->getWopiEndpointBaseUrl() . 'ocs/v2.php/apps/richdocuments/api/v1/file', $options);
		} catch (\GuzzleHttp\Exception\ClientException $e) {
			$this->response = $e->getResponse();
		}
	}

	/**
	 * @Then /^the WOPI HTTP status code should be "([^"]*)"$/
	 * @param int $statusCode
	 */
	public function theHTTPStatusCodeShouldBe($statusCode): void {
		Assert::assertEquals($statusCode, $this->response->getStatusCode());
	}

	/**
	 * @Given /^Collabora fetches and receives the following in the checkFileInfo response$/
	 */
	public function collaboraReceivesTheFollowingInTheCheckFileInfoResponse(TableNode $table): void {
		$this->collaboraFetchesCheckfileinfo();
		foreach ($table->getRows() as $row) {
			$key = $row[0];
			$actual = $this->checkFileInfoResult[$key];
			$expected = $row[1];
			Assert::assertEquals((string)$expected, (string)$actual, $key . ' does not match the expected value');
		}
	}

	/**
	 * @Then /^checkFileInfo "([^"]*)" is "([^"]*)"$/
	 */
	public function checkfileinfoIs($key, $value): void {
		\PHPUnit\Framework\Assert::assertEquals($value, $this->checkFileInfoResult[$key]);
	}

	/**
	 * @Then /^checkFileInfo "([^"]*)" matches "([^"]*)"$/
	 */
	public function checkfileinfoMatches($key, $regex): void {
		\PHPUnit\Framework\Assert::assertRegExp($regex, $this->checkFileInfoResult[$key]);
	}

	/**
	 * @Then /^checkFileInfo "([^"]*)" is true$/
	 */
	public function checkfileinfoIsTrue($key): void {
		\PHPUnit\Framework\Assert::assertTrue($this->checkFileInfoResult[$key]);
	}

	/**
	 * @Then /^checkFileInfo "([^"]*)" is false$/
	 */
	public function checkfileinfoIsFalse($key): void {
		\PHPUnit\Framework\Assert::assertFalse($this->checkFileInfoResult[$key]);
	}

	/**
	 * @Then /^checkFileInfo "([^"]*)" is not set/
	 */
	public function checkfileinfoIsNotSet($key): void {
		\PHPUnit\Framework\Assert::assertArrayNotHasKey($key, $this->checkFileInfoResult);
	}

	/**
	 * @Then /^checkFileInfo "([^"]*)" contains "([^"]*)"$/
	 */
	public function checkfileinfoContains($key, $nestedKey): void {
		\PHPUnit\Framework\Assert::assertArrayHasKey($nestedKey, $this->checkFileInfoResult[$key]);
	}

	/**
	 * @Then /^checkFileInfo "([^"]*)" does not contain "([^"]*)"$/
	 */
	public function checkfileinfoDoesNotContain($key, $nestedKey): void {
		\PHPUnit\Framework\Assert::assertArrayNotHasKey($nestedKey, $this->checkFileInfoResult[$key]);
	}

	/**
	 * @Given /^Collabora downloads the file$/
	 */
	public function collaboraDownloadsTheFile(): void {
		$this->downloadTheFile();
	}

	/**
	 * @Given /^the browser downloads the file$/
	 */
	public function theBrowserDownloadsTheFile(): void {
		$this->downloadTheFile(self::SCRIPT_FETCH_HEADERS);
	}

	/**
	 * @Given /^the browser downloads the file from the address bar$/
	 */
	public function theBrowserDownloadsTheFileFromTheAddressBar(): void {
		$this->downloadTheFile(self::NAVIGATION_HEADERS);
	}

	/**
	 * @Given /^the browser downloads a byte range of the file$/
	 */
	public function theBrowserDownloadsAByteRangeOfTheFile(): void {
		$this->downloadTheFile(array_merge(self::SCRIPT_FETCH_HEADERS, ['Range' => 'bytes=0-1023']));
	}

	/**
	 * @Then /^no file contents were served$/
	 */
	public function noFileContentsWereServed(): void {
		Assert::assertSame([], json_decode(file_get_contents($this->downloadedFile), true), 'Expected the WOPI error payload, got a response body');
	}

	private function downloadTheFile(array $headers = []): void {
		$fp = fopen($this->downloadedFile, 'w');
		$client = new Client();
		try {
			$this->response = $client->get(
				$this->getWopiEndpointBaseUrl() . 'index.php/apps/richdocuments/wopi/files/' . $this->fileId . '/contents?access_token=' . $this->wopiToken,
				[ 'sink' => $fp, 'headers' => $headers ]
			);
		} catch (\GuzzleHttp\Exception\ClientException $e) {
			$this->response = $e->getResponse();
		} finally {
			fclose($fp);
		}
	}

	/**
	 * @Then /^the file is equal to "([^"]*)"$/
	 */
	public function theFileIsEqual($comparison): void {
		$fp1 = fopen($this->downloadedFile, 'r');
		$fp2 = fopen($comparison, 'r');
		\PHPUnit\Framework\Assert::assertTrue($this->compareFiles($fp1, $fp2));
	}

	/**
	 * @Then /^the file is not equal to "([^"]*)"$/
	 */
	public function theFileIsNotEqual($comparison): void {
		$fp1 = fopen($this->downloadedFile, 'r');
		$fp2 = fopen($comparison, 'r');
		\PHPUnit\Framework\Assert::assertFalse($this->compareFiles($fp1, $fp2));
	}

	private function compareFiles($fp1, $fp2) {
		$result = true;
		while (!feof($fp1)) {
			if (fread($fp1, 8192) != fread($fp2, 8192)) {
				$result = false;
				break;
			}
		}

		fclose($fp1);
		fclose($fp2);
		return $result;
	}

	/**
	 * @Then /^Collabora downloads the file and it is equal to "([^"]*)"$/
	 */
	public function collaboraDownloadsTheFileAndItIsEqualTo($arg1): void {
		$this->collaboraDownloadsTheFile();
		$this->theFileIsEqual($arg1);
	}

	/**
	 * @Given /^Collabora can save the file with the content of "([^"]*)"$/
	 */
	public function collaboraCanSaveTheFileWithTheContentOf($arg1): void {
		$this->collaboraPuts($arg1);
		$this->collaboraDownloadsTheFile();
		$this->theFileIsEqual($arg1);
	}

	/**
	 * @Given /^Collabora can not save the file with the content of "([^"]*)"$/
	 */
	public function collaboraCanNotSaveTheFileWithTheContentOf($arg1): void {
		$this->collaboraPuts($arg1);
		Assert::assertEquals(403, $this->response->getStatusCode(), 'Permission should be denied');
		$this->collaboraDownloadsTheFile();
		$this->theFileIsNotEqual($arg1);
	}

	/**
	 * @Then /^both Collabora files used the same file id$/
	 */
	public function bothCollaboraFilesUsedTheSameFileId(): void {
		if (count($this->fileIds) <= 1) {
			throw new \Exception('Less than two file ids available for comparison');
		}
		[$current] = explode('_', $this->fileIds[count($this->fileIds) - 1]);
		[$previous] = explode('_', $this->fileIds[count($this->fileIds) - 2]);
		Assert::assertEquals($current, $previous);
	}

	/**
	 * @Then /^both Collabora files used a different file id$/
	 */
	public function bothCollaboraFilesUsedADifferentFileId(): void {
		if (count($this->fileIds) <= 1) {
			throw new \Exception('Less than two file ids available for comparison');
		}
		var_dump($this->fileIds);
		[$current] = explode('_', $this->fileIds[count($this->fileIds) - 1]);
		[$previous] = explode('_', $this->fileIds[count($this->fileIds) - 2]);
		Assert::assertNotEquals($current, $previous);
	}

	/**
	 * @Given /^Collabora saves the content of "([^"]*)" as "([^"]*)"$/
	 */
	public function collaboraSavesTheFileAs($source, $newName): void {
		$file = Utils::streamFor(fopen($source, 'r'));
		$client = new Client();
		$options = [
			'body' => $file,
			'headers' => [
				'X-COOL-WOPI-Timestamp' => $this->checkFileInfoResult['LastModifiedTime'],
				'X-WOPI-SuggestedTarget' => $newName,
				'X-WOPI-Override' => 'PUT_RELATIVE',
			]
		];
		try {
			$this->response = $client->post($this->getWopiEndpointBaseUrl() . 'index.php/apps/richdocuments/wopi/files/' . $this->fileId . '?access_token=' . $this->wopiToken, $options);
		} catch (\GuzzleHttp\Exception\ClientException $e) {
			$this->response = $e->getResponse();
		}
	}

	public function collaboraRenamesTo($fileId, $newName): void {
		$client = new Client();
		$options = [
			'headers' => [
				'X-COOL-WOPI-Timestamp' => $this->checkFileInfoResult['LastModifiedTime'],
				'X-WOPI-RequestedName' => $newName,
				'X-WOPI-Override' => 'RENAME_FILE',
			],
		];

		try {
			$this->response = $client->post($this->getWopiEndpointBaseUrl() . 'index.php/apps/richdocuments/wopi/files/' . $fileId . '?access_token=' . $this->wopiToken, $options);
		} catch (\GuzzleHttp\Exception\ClientException $e) {
			$this->response = $e->getResponse();
		}
	}

	/**
	 * @When /^Collabora fetches checkFileInfo for version "([^"]*)"$/
	 */
	public function collaboraFetchesCheckFileInfoForVersion($version): void {
		$client = new Client();
		// Ensure we set the version as the third underscore-separated part
		$arr = explode('_', $this->fileId);
		if (count($arr) >= 3) {
			$arr[2] = (string)$version;
		} else {
			$arr[] = (string)$version;
		}
		$fid = implode('_', $arr);
		$options = [];
		try {
			$this->response = $client->get($this->getWopiEndpointBaseUrl() . 'index.php/apps/richdocuments/wopi/files/' . $fid . '?access_token=' . $this->wopiToken, $options);
			$this->checkFileInfoResult = json_decode($this->response->getBody()->getContents(), true);
		} catch (\GuzzleHttp\Exception\ClientException $e) {
			$this->response = $e->getResponse();
		}
	}

	/**
	 * @When /^I perform "(\d+)" guest checkFileInfo requests$/
	 */
	public function performGuestCheckFileInfoRequests($count): void {
		$client = new Client();
		$last = null;
		for ($i = 0; $i < intval($count); $i++) {
			try {
				$resp = $client->get($this->getWopiEndpointBaseUrl() . 'index.php/apps/richdocuments/wopi/files/' . $this->fileId . '?access_token=' . $this->wopiToken);
				$last = $resp;
			} catch (\GuzzleHttp\Exception\ClientException $e) {
				$last = $e->getResponse();
			}
			$this->response = $last;
		}
	}

	/**
	 * @Given User :user remembers the file id of :path as :name
	 */
	public function userRemembersTheFileIdAs(string $user, string $path, string $name): void {
		$davClient = $this->filesContext->getSabreClient($user);
		$result = $davClient->propFind($this->filesContext->makeSabrePath($user, $path), ['{http://owncloud.org/ns}fileid']);
		$this->namedFileIds[$name] = (int)$result['{http://owncloud.org/ns}fileid'];
	}

	/**
	 * @When Collabora asks linkaccess for :name
	 */
	public function collaboraAsksLinkAccessFor(string $name): void {
		$this->postLinkAccess([$this->serverContext->getBaseUrl() . 'index.php/f/' . $this->namedFileIds[$name]]);
	}

	/**
	 * @When Collabora asks linkaccess for :name under the web root :webroot
	 */
	public function collaboraAsksLinkAccessForUnderTheWebRoot(string $name, string $webroot): void {
		$this->postLinkAccess([$this->serverContext->getBaseUrl() . trim($webroot, '/') . '/index.php/f/' . $this->namedFileIds[$name]]);
	}

	private function postLinkAccess(array $persistentLinks): void {
		$client = new Client();
		$options = ['json' => ['PersistentLinks' => $persistentLinks]];
		try {
			$this->response = $client->post($this->getWopiEndpointBaseUrl() . 'index.php/apps/richdocuments/wopi/files/' . $this->fileId . '/linkaccess?access_token=' . $this->wopiToken, $options);
		} catch (\GuzzleHttp\Exception\ClientException $e) {
			$this->response = $e->getResponse();
		}
		$this->linkAccessResult = json_decode((string)$this->response->getBody(), true);
	}

	/**
	 * @Then linkaccess link :index has :key :value
	 */
	public function linkAccessLinkHas(string $index, string $key, string $value): void {
		Assert::assertEquals($value, (string)$this->linkAccessResult['Links'][(int)$index][$key]);
	}

	/**
	 * @Then linkaccess link :index has a non-empty :key
	 */
	public function linkAccessLinkHasANonEmpty(string $index, string $key): void {
		Assert::assertNotEmpty($this->linkAccessResult['Links'][(int)$index][$key] ?? null);
	}

	/**
	 * @Then linkaccess link :index names the file :name
	 */
	public function linkAccessLinkNamesTheFile(string $index, string $name): void {
		Assert::assertStringContainsString('/wopi/files/' . $this->namedFileIds[$name] . '_', $this->linkAccessResult['Links'][(int)$index]['WOPISrc']);
	}

	/**
	 * @When User :user asks for the links of :name in the open document
	 */
	public function userAsksForTheLinksInTheOpenDocument(string $user, string $name): void {
		$this->requestLinks($user, $name, null);
	}

	/**
	 * @When User :user asks for the links of :name with the current access token
	 */
	public function userAsksForTheLinksWithTheCurrentAccessToken(string $user, string $name): void {
		$this->requestLinks($user, $name, $this->wopiToken);
	}

	private function requestLinks(string $user, string $name, ?string $accessToken): void {
		$this->serverContext->usingWebAsUser($user);
		$this->serverContext->sendJSONRequest('POST', 'index.php/apps/richdocuments/links', array_filter([
			'wopiSrc' => $this->serverContext->getBaseUrl() . 'index.php/apps/richdocuments/wopi/files/' . $this->fileId,
			'fileIds' => [$this->namedFileIds[$name]],
			'accessToken' => $accessToken,
		]));
	}

	/**
	 * @Then links entry :index has :key :value
	 */
	public function linksEntryHas(string $index, string $key, string $value): void {
		Assert::assertEquals($value, (string)$this->serverContext->getOCSResponse()['links'][(int)$index][$key]);
	}
}
