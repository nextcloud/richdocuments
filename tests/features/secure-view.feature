Feature: API

	Background:
		Given user "user1" exists
		And user "user2" exists
		And admin enables secure view

	Scenario: Download button is not shown in public shares
		Given as user "user1"
		And User "user1" creates a folder "NewFolder"
		And User "user1" uploads file "./../emptyTemplates/template.odt" to "/NewFolder/file.odt"
		And as "user1" create a share with
			| path      | /NewFolder |
			| shareType | 3          |
		Then the download button for "/NewFolder/file.odt" will be visible to "user1"
		And the download button for "file.odt" will not be visible in the last link share

	Scenario: Download button is not shown in internal read-only shares
		Given as user "user1"
		And User "user1" creates a folder "NewFolder"
		And User "user1" uploads file "./../emptyTemplates/template.odt" to "/NewFolder/file.odt"
		And as "user1" create a share with
			| path        | /NewFolder |
			| shareType   | 0          |
			| shareWith   | user2        |
			| permissions | 1           |
		Then the download button for "/NewFolder/file.odt" will not be visible to "user2"

	Scenario: Download button is shown in internal shares
		Given as user "user1"
		And User "user1" creates a folder "NewFolder"
		And User "user1" uploads file "./../emptyTemplates/template.odt" to "/NewFolder/file.odt"
		And as "user1" create a share with
			| path        | /NewFolder |
			| shareType   | 0          |
			| shareWith   | user2        |
			| permissions | 31           |
		Then the download button for "/NewFolder/file.odt" will be visible to "user2"

	Scenario: Opening locally is not offered under secure view
		Given as user "user1"
		And User "user1" creates a folder "NewFolder"
		And User "user1" uploads file "./../emptyTemplates/template.odt" to "/NewFolder/file.odt"
		And as "user1" create a share with
			| path        | /NewFolder |
			| shareType   | 0          |
			| shareWith   | user2      |
			| permissions | 1          |
		When User "user2" requests a token for "/NewFolder/file.odt"
		Then the token response "canOpenLocally" is false

	Scenario: Opening locally is offered when secure view does not apply
		Given as user "user1"
		And User "user1" creates a folder "NewFolder"
		And User "user1" uploads file "./../emptyTemplates/template.odt" to "/NewFolder/file.odt"
		And as "user1" create a share with
			| path        | /NewFolder |
			| shareType   | 0          |
			| shareWith   | user2      |
			| permissions | 31         |
		When User "user2" requests a token for "/NewFolder/file.odt"
		Then the token response "canOpenLocally" is true

	Scenario: Save As is forbidden under secure view even for a writable non-guest token
		Given as user "user1"
		And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
		And as "user1" create a share with
			| path      | /file.odt |
			| shareType | 3         |
		And Updating last share with
			| permissions | 3 |
		And the user opens the share link
		And Collabora fetches checkFileInfo
		And checkFileInfo "UserCanWrite" is true
		And checkFileInfo "UserCanNotWriteRelative" is true
		And Collabora saves the content of "./../emptyTemplates/template.ods" as "/secure-view-saveas.odt"
		And the WOPI HTTP status code should be "403"
		And as "user1" the file "/secure-view-saveas.odt" does not exist

	# The browser is handed the same access token as Collabora. Without a proof key or an
	# allow list the two are told apart by the Sec-Fetch-* headers, which only browsers send.

	Scenario: The file contents are not served to the browser of an internal view-only share recipient
		Given as user "user1"
		And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
		And as "user1" create a share with
			| path        | /file.odt |
			| shareType   | 0         |
			| shareWith   | user2     |
			| permissions | 1         |
			| attributes  | [{"scope":"permissions","key":"download","value":false}] |
		And User "user2" opens "/file.odt"
		And Collabora fetches checkFileInfo
		And checkFileInfo "DisableExport" is true
		When the browser downloads the file
		Then the WOPI HTTP status code should be "403"
		And no file contents were served

	Scenario Outline: A public link visitor in secure view is not served <request>
		Given as user "user1"
		And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
		And as "user1" create a share with
			| path      | /file.odt |
			| shareType | 3         |
		And Updating last share with
			| hideDownload | true |
		And a guest opens the share link
		When the browser downloads <request>
		Then the WOPI HTTP status code should be "403"
		And no file contents were served

		Examples:
			| request                       |
			| the file from the address bar |
			| a byte range of the file      |

	Scenario: The file contents are served to the browser when secure view does not apply
		Given as user "user1"
		And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
		And User "user1" opens "/file.odt"
		When the browser downloads the file
		Then the WOPI HTTP status code should be "200"
		And the file is equal to "./../emptyTemplates/template.odt"

	Scenario: The file contents are served to the editor under secure view
		Given as user "user1"
		And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
		And as "user1" create a share with
			| path      | /file.odt |
			| shareType | 3         |
		And Updating last share with
			| hideDownload | true |
		And a guest opens the share link
		And Collabora fetches checkFileInfo
		And checkFileInfo "DisableExport" is true
		When Collabora downloads the file
		Then the WOPI HTTP status code should be "200"
		And the file is equal to "./../emptyTemplates/template.odt"
