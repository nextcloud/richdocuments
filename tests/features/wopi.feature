Feature: WOPI

  Background:
    Given user "user1" exists
    Given user "user2" exists

  Scenario: Create a new wopi token for a user and open it
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    Then User "user1" opens "/file.odt"
    And Collabora fetches checkFileInfo
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName     | file.odt          |
      | OwnerId          | user1             |
      | UserId           | user1             |
      | UserFriendlyName | user1-displayname |
    And checkFileInfo "UserCanWrite" is true

  Scenario: Fetch checkFileInfo for public share link
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    And as "user1" create a share with
      | path      | /file.odt |
      | shareType | 3         |
    Then Using web as guest
    And a guest opens the share link
    And Collabora fetches checkFileInfo
    And checkFileInfo "BaseFileName" is "file.odt"
    And checkFileInfo "UserId" matches "/Guest-/"
    And checkFileInfo "OwnerId" is "user1"
    And checkFileInfo "UserCanWrite" is false
    And Collabora saved the file with the content of "./../emptyTemplates/template.ods"
    And the WOPI HTTP status code should be "403"
    And Collabora downloads the file
    Then the file is equal to "./../emptyTemplates/template.odt"

  Scenario: Open a file in a folder shared by link
    Given as user "user1"
    And User "user1" creates a folder "NewFolder"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/NewFolder/file.odt"
    And as "user1" create a share with
      | path      | /NewFolder |
      | shareType | 3          |
    Then User "user1" opens "/NewFolder/file.odt"
    And Collabora fetches checkFileInfo
    Then Using web as guest
    And a guest opens the file "file.odt" of the shared link
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName | file.odt |
      | UserCanWrite |          |
      | OwnerId      | user1    |
    And checkFileInfo "UserId" matches "/Guest-/"
    And Collabora downloads the file and it is equal to "./../emptyTemplates/template.odt"
    And Collabora can not save the file with the content of "./../emptyTemplates/template.ods"
    Then both Collabora files used the same file id

  Scenario: Open a file in a folder shared by link with a guest name
    Given as user "user1"
    And User "user1" creates a folder "NewFolder"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/NewFolder/file.odt"
    And as "user1" create a share with
      | path      | /NewFolder |
      | shareType | 3          |
    Then User "user1" opens "/NewFolder/file.odt"
    And Collabora fetches checkFileInfo
    Then Using web as guest
    And a guest opens the file "file.odt" of the shared link as "Anonymous"
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName     | file.odt          |
      | UserCanWrite     |                   |
      | OwnerId          | user1             |
      | UserFriendlyName | Anonymous (Guest) |
    And checkFileInfo "UserId" matches "/Guest-/"
    And Collabora downloads the file and it is equal to "./../emptyTemplates/template.odt"
    And Collabora can not save the file with the content of "./../emptyTemplates/template.ods"
    Then both Collabora files used the same file id

  Scenario: Open a file in a folder shared by link as the owner
    Given as user "user1"
    And User "user1" creates a folder "NewFolder"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/NewFolder/file.odt"
    And as "user1" create a share with
      | path      | /NewFolder |
      | shareType | 3          |
    Then User "user1" opens "/NewFolder/file.odt"
    And Collabora fetches checkFileInfo
    And User "user1" opens the file "file.odt" of the shared link
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName | file.odt |
      | UserCanWrite |          |
      | OwnerId      | user1    |
      | UserId       | user1    |
    And Collabora downloads the file and it is equal to "./../emptyTemplates/template.odt"
    And Collabora can not save the file with the content of "./../emptyTemplates/template.ods"
    Then both Collabora files used the same file id

  Scenario: Fetch checkFileInfo for public share link as the owner
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    And as "user1" create a share with
      | path        | /file.odt |
      | shareType   | 3         |
    And the user opens the share link
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName | file.odt |
      | UserCanWrite |          |
      | OwnerId      | user1    |
      | UserId       | user1    |
    And Collabora downloads the file and it is equal to "./../emptyTemplates/template.odt"
    And Collabora can not save the file with the content of "./../emptyTemplates/template.ods"

  Scenario: Fetch checkFileInfo for public share link with download hidden
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    And as "user1" create a share with
      | path      | /file.odt |
      | shareType | 3         |
    Then Using web as guest
    And a guest opens the share link
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName     | file.odt |
      | UserCanWrite     |          |
      | OwnerId          | user1    |
      | DisablePrint     |          |
      | DisableExport    |          |
      | DisableCopy      |          |
      | HidePrintOption  |          |
      | HideExportOption |          |
    And Updating last share with
      | hideDownload | true |
    Then Using web as guest
    And a guest opens the share link
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName     | file.odt |
      | UserCanWrite     |          |
      | OwnerId          | user1    |
      | DisablePrint     | 1        |
      | DisableExport    | 1        |
      | DisableCopy      | 1        |
      | HidePrintOption  | 1        |
      | HideExportOption | 1        |

  Scenario: Fetch checkFileInfo for public share link with write permission
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    And as "user1" create a share with
      | path      | /file.odt |
      | shareType | 3         |
    And Updating last share with
      | permissions | 3 |
    Then Using web as guest
    And a guest opens the share link as "Anonymous"
    And Collabora fetches checkFileInfo
    And checkFileInfo "BaseFileName" is "file.odt"
    And checkFileInfo "UserId" matches "/Guest-/"
    And checkFileInfo "OwnerId" is "user1"
    And checkFileInfo "UserCanWrite" is true
    And Collabora downloads the file
    Then the file is equal to "./../emptyTemplates/template.odt"
    And Collabora saved the file with the content of "./../emptyTemplates/template.odt"
    And Collabora downloads the file
    Then the file is equal to "./../emptyTemplates/template.odt"

  Scenario: Save a file as the owner
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    Then User "user1" opens "/file.odt"
    And Collabora fetches checkFileInfo
    And Collabora downloads the file
    Then the file is equal to "./../emptyTemplates/template.odt"
    And checkFileInfo "UserCanWrite" is true
    And Collabora saved the file with the content of "./../emptyTemplates/template.odt"
    And Collabora downloads the file
    Then the file is equal to "./../emptyTemplates/template.odt"


  Scenario: Save a file as guest with write permissions
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    And as "user1" create a share with
      | path      | /file.odt |
      | shareType | 3         |
    And Updating last share with
      | permissions | 3 |
    And the HTTP status code should be "200"
    Then Using web as guest
    And a guest opens the share link as "My name"
    And Collabora fetches checkFileInfo
    And checkFileInfo "BaseFileName" is "file.odt"
    And checkFileInfo "UserId" matches "/Guest-/"
    And checkFileInfo "UserFriendlyName" is "My name (Guest)"
    And checkFileInfo "OwnerId" is "user1"
    And checkFileInfo "UserCanWrite" is true
    And Collabora downloads the file
    Then the file is equal to "./../emptyTemplates/template.odt"
    And Collabora saved the file with the content of "./../emptyTemplates/template.ods"
    And Collabora downloads the file
    Then the file is equal to "./../emptyTemplates/template.ods"

  Scenario: Save a file as guest without name with write permissions
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    And as "user1" create a share with
      | path      | /file.odt |
      | shareType | 3         |
    And Updating last share with
      | permissions | 3 |
    And the HTTP status code should be "200"
    Then Using web as guest
    And a guest opens the share link without guest name
    And Collabora fetches checkFileInfo
    And checkFileInfo "BaseFileName" is "file.odt"
    And checkFileInfo "UserId" matches "/Guest-/"
    And checkFileInfo "UserFriendlyName" is "Anonymous guest"
    And checkFileInfo "OwnerId" is "user1"
    And checkFileInfo "UserCanWrite" is true
    And Collabora downloads the file
    Then the file is equal to "./../emptyTemplates/template.odt"
    And Collabora saved the file with the content of "./../emptyTemplates/template.ods"
    And Collabora downloads the file
    Then the file is equal to "./../emptyTemplates/template.ods"

  Scenario: Create different WOPI file ids
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file1.odt"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file2.odt"
    Then User "user1" opens "/file1.odt"
    And Collabora fetches checkFileInfo
    Then User "user1" opens "/file2.odt"
    And Collabora fetches checkFileInfo
    Then both Collabora files used a different file id

  Scenario: Open a shared file
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file-readonly.odt"
    And as "user1" create a share with
      | path        | /file-readonly.odt |
      | shareType   | 0                  |
      | shareWith   | user2              |
      | permissions | 1                  |
    Then User "user2" opens "/file-readonly.odt"
    And Collabora fetches checkFileInfo
    And Collabora downloads the file and it is equal to "./../emptyTemplates/template.odt"
    And checkFileInfo "UserCanWrite" is false
    And Collabora can not save the file with the content of "./../emptyTemplates/template.ods"


  Scenario: Open a shared file with write permissions
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file-rw.odt"
    And as "user1" create a share with
      | path        | /file-rw.odt |
      | shareType   | 0            |
      | shareWith   | user2        |
      | permissions | 31           |
    Then User "user2" opens "/file-rw.odt"
    And Collabora fetches checkFileInfo
    And checkFileInfo "UserCanWrite" is true
    And Collabora downloads the file and it is equal to "./../emptyTemplates/template.odt"
    And Collabora can save the file with the content of "./../emptyTemplates/template.ods"

  Scenario: Open a reshared file with read permissions
    Given user "user3" exists
    When as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file-reshare-ro.odt"
    And as "user1" create a share with
      | path        | /file-reshare-ro.odt |
      | shareType   | 0                    |
      | shareWith   | user2                |
      | permissions | 31                   |
    And as user "user2"
    And as "user2" create a share with
      | path        | /file-reshare-ro.odt |
      | shareType   | 0                    |
      | shareWith   | user3                |
      | permissions | 1                    |
    Then User "user3" opens "/file-reshare-ro.odt"
    And Collabora fetches checkFileInfo
    And Collabora downloads the file
    Then the file is equal to "./../emptyTemplates/template.odt"
    And checkFileInfo "UserCanWrite" is false
    And Collabora downloads the file and it is equal to "./../emptyTemplates/template.odt"


  Scenario: Create a new wopi token from a template for a user and open it
    Given as user "user1"
    And user "user1" fetches the document template list
    And user "user1" creates a new file "/file.odt" from a template
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName     | file.odt          |
      | OwnerId          | user1             |
      | UserId           | user1             |
      | UserFriendlyName | user1-displayname |
    And checkFileInfo "UserCanWrite" is true
    And TemplateSource is set


  Scenario: Save as
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file-origin.odt"
    Then User "user1" opens "/file-origin.odt"
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName     | file-origin.odt          |
      | OwnerId          | user1             |
      | UserId           | user1             |
      | UserFriendlyName | user1-displayname |
    And checkFileInfo "UserCanWrite" is true
    And Collabora saves the content of "./../emptyTemplates/template.ods" as "saveas.odt"
    And the WOPI HTTP status code should be "200"

    Then User "user1" opens "/saveas.odt"
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName     | saveas.odt         |
      | OwnerId          | user1             |
      | UserId           | user1             |
      | UserFriendlyName | user1-displayname |
    And Collabora downloads the file
    And Collabora downloads the file and it is equal to "./../emptyTemplates/template.ods"

  Scenario: Save as different user
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file-origin.odt"
    And as "user1" create a share with
      | path        | /file-origin.odt |
      | shareType   | 0                |
      | shareWith   | user2            |
      | permissions | 31               |
    Then User "user2" opens "/file-origin.odt"
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName     | file-origin.odt    |
      | OwnerId          | user1             |
      | UserId           | user2             |
      | UserFriendlyName | user2-displayname |
    And Collabora saves the content of "./../emptyTemplates/template.ods" as "/saveas.odt"
    And the WOPI HTTP status code should be "200"

    Then User "user2" opens "/saveas.odt"
    And Collabora fetches and receives the following in the checkFileInfo response
      | BaseFileName     | saveas.odt         |
      | OwnerId          | user2             |
      | UserId           | user2             |
      | UserFriendlyName | user2-displayname |
    And Collabora downloads the file
    And Collabora downloads the file and it is equal to "./../emptyTemplates/template.ods"

  Scenario: Guest cannot Save As on a write-enabled share link
    Given as user "user1"
    And User "user1" creates a folder "SharedFolder"
    And as "user1" create a share with
      | path        | /SharedFolder |
      | shareType   | 3             |
    And Updating last share with
      | permissions | 31 |
    And Create new document as guest with file name "some-guest-document.odt"
    And as "user1" the file "/SharedFolder/some-guest-document.odt" exists
    And a guest opens the file "some-guest-document.odt" of the shared link
    And Collabora fetches checkFileInfo
    And checkFileInfo "UserCanNotWriteRelative" is true
    And Collabora saves the content of "./../emptyTemplates/template.ods" as "/saved-as-guest-document.odt"
    And the WOPI HTTP status code should be "403"
    And as "user1" the file "/SharedFolder/saved-as-guest-document.odt" does not exist
    And as "user1" the file "/saved-as-guest-document.odt" does not exist

  Scenario: Rename file on share link
    Given as user "user1"

    And User "user1" creates a folder "/SharedFolder"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/SharedFolder/file.odt"
    And as "user1" create a share with
      | path        | /SharedFolder |
      | shareType   | 3             |
    And Updating last share with
      | permissions | 31 |
    And User "user1" opens the file "file.odt" of the shared link
    And Collabora fetches checkFileInfo

    And as "user1" rename "/SharedFolder/file.odt" to "renamed_file"
    And as "user1" the file "/SharedFolder/renamed_file.odt" exists
    And as "user1" the file "/SharedFolder/file.odt" does not exist
    And as "user1" the file "/renamed_file.odt" does not exist


  Scenario: Public share cannot request a specific saved version
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    And as "user1" create a share with
      | path      | /file.odt |
      | shareType | 3         |
    Then Using web as guest
    And a guest opens the share link
    When Collabora fetches checkFileInfo for version "1"
    Then the WOPI HTTP status code should be "403"

  Scenario: Federation endpoint rejects non-initiator tokens
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/federation-reject-test.odt"
    When User "user1" opens "/federation-reject-test.odt"
    And I POST the WOPI access token to the federation endpoint
    Then the HTTP status code should be "404"

  Scenario: Guest repeated checkFileInfo requests are rate-limited
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    And as "user1" create a share with
      | path      | /file.odt |
      | shareType | 3         |
    Then Using web as guest
    And a guest opens the share link
    When I perform "11" guest checkFileInfo requests
    Then the WOPI HTTP status code should be "429"

  Scenario: The electronic signature secret is withheld from an unverified caller
    Given as user "user1"
    And electronic signature credentials are configured
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    When User "user1" opens "/file.odt"
    And Collabora fetches checkFileInfo
    Then checkFileInfo "ServerPrivateInfo" does not contain "ESignatureSecret"

  Scenario: The electronic signature secret is sent to a verified caller
    Given as user "user1"
    And electronic signature credentials are configured
    And the WOPI allow list matches any address
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/file.odt"
    When User "user1" opens "/file.odt"
    And Collabora fetches checkFileInfo
    Then checkFileInfo "ServerPrivateInfo" contains "ESignatureSecret"

  Scenario: Linked presentations are not resolved for an unverified caller
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/a.odp"
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/b.odp"
    And User "user1" remembers the file id of "/b.odp" as "b"
    When User "user1" opens "/a.odp"
    And Collabora asks linkaccess for "b"
    Then the WOPI HTTP status code should be "200"
    And linkaccess link 0 has "Status" "403"

  Scenario: A linked presentation is resolved for a verified caller
    Given as user "user1"
    And the WOPI allow list matches any address
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/a.odp"
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/b.odp"
    And User "user1" remembers the file id of "/b.odp" as "b"
    When User "user1" opens "/a.odp"
    And Collabora asks linkaccess for "b"
    Then linkaccess link 0 has "BaseFileName" "b.odp"
    And linkaccess link 0 names the file "b"
    And linkaccess link 0 has a non-empty "AccessToken"

  Scenario: A link to a text document is not resolved
    Given as user "user1"
    And the WOPI allow list matches any address
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/a.odp"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/notes.odt"
    And User "user1" remembers the file id of "/notes.odt" as "notes"
    When User "user1" opens "/a.odp"
    And Collabora asks linkaccess for "notes"
    Then linkaccess link 0 has "Status" "403"

  Scenario: A link to a file of another user is not found
    Given as user "user1"
    And the WOPI allow list matches any address
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/a.odp"
    And User "user2" uploads file "./../emptyTemplates/template.odp" to "/other.odp"
    And User "user2" remembers the file id of "/other.odp" as "other"
    When User "user1" opens "/a.odp"
    And Collabora asks linkaccess for "other"
    Then linkaccess link 0 has "Status" "404"

  Scenario: A link under another web root is not found
    Given as user "user1"
    And the WOPI allow list matches any address
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/a.odp"
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/b.odp"
    And User "user1" remembers the file id of "/b.odp" as "b"
    When User "user1" opens "/a.odp"
    And Collabora asks linkaccess for "b" under the web root "school"
    Then linkaccess link 0 has "Status" "404"

  Scenario: Links are not resolved in a read-only view
    Given as user "user1"
    And the WOPI allow list matches any address
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/a.odp"
    And as "user1" create a share with
      | path        | /a.odp |
      | shareType   | 0      |
      | shareWith   | user2  |
      | permissions | 1      |
    And User "user2" uploads file "./../emptyTemplates/template.odp" to "/b.odp"
    And User "user2" remembers the file id of "/b.odp" as "b"
    When User "user2" opens "/a.odp"
    And Collabora fetches checkFileInfo
    And Collabora asks linkaccess for "b"
    Then checkFileInfo "SupportsLinkAccess" is false
    And linkaccess link 0 has "Status" "403"

  Scenario: The links endpoint returns an entry for a picked presentation
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/a.odp"
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/b.odp"
    And User "user1" remembers the file id of "/b.odp" as "b"
    When User "user1" opens "/a.odp"
    And User "user1" asks for the links of "b" in the open document
    Then the HTTP status code should be 200
    And links entry 0 has "BaseFileName" "b.odp"

  Scenario: The links endpoint refuses a text document
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/a.odp"
    And User "user1" uploads file "./../emptyTemplates/template.odt" to "/notes.odt"
    And User "user1" remembers the file id of "/notes.odt" as "notes"
    When User "user1" opens "/a.odp"
    And User "user1" asks for the links of "notes" in the open document
    Then the HTTP status code should be 400

  Scenario: The links endpoint refuses the access token of another user
    Given as user "user1"
    And User "user1" uploads file "./../emptyTemplates/template.odp" to "/b.odp"
    And User "user1" remembers the file id of "/b.odp" as "b"
    And User "user2" uploads file "./../emptyTemplates/template.odp" to "/a.odp"
    When User "user2" opens "/a.odp"
    And User "user1" asks for the links of "b" with the current access token
    Then the HTTP status code should be 403
