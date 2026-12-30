<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Remote links for slide import

Collabora Online 26.04.6.3 and later can read slides from another presentation of the same
Nextcloud instance. In the slide import pane of a presentation, the user adds other
presentations and inserts their slides, as copies or as linked slides that can be refreshed
when the other presentation changes. Collabora Online opens the other presentation itself,
in a read only session with a token of the same user, so the user never opens it in another
tab.

## Requirements

- The Collabora Online server has `remote_links.enable` set to `true` in `coolwsd.xml`.
  The server then reports `hasSlideImportSupport` in its capabilities, and Nextcloud Office
  offers the feature.
- The user is logged in. Public links, guest sessions, direct editing on mobile and
  federated documents cannot add presentations, and the presentations they already name are
  shown as denied.
- The picked presentation is readable by the user, is not on a share that forbids
  downloading, and is not shown with a watermark.
- The `linkaccess` request can be verified to come from the Collabora Online server, through
  a WOPI proof key or the WOPI allow list, as described for the electronic signature settings
  in [app settings](app_settings.md). The answer carries access tokens for other files of the
  user, and the access token of the open document is no proof of origin, because the browser
  holds it too. Without that verification every link is shown as denied and a warning is
  logged.
- When the Collabora Online URL is a cluster proxy that loads the editor from regional
  servers, those servers are listed in `remote_links_origins`, separated by commas or spaces:

  ```
  occ config:app:set richdocuments remote_links_origins --value="https://cool-eu.example.com https://cool-us.example.com"
  ```

  The editor names the server it runs on as the endpoint for adding presentations. The page
  only posts there when it is the origin of the Collabora Online URL or one of these, and the
  content security policy of the page allows connections to them.

## What Nextcloud stores

Nothing. Each link is saved inside the presentation as its persistent link, which is the
internal link of the other file, `https://<nextcloud>/index.php/f/<file id>`, the same link
the sharing sidebar offers. A file keeps its id when it is renamed or moved, so the link stays
valid. A link whose host or web root is not this instance's, for example in a presentation
copied from another instance, is shown as missing, and the user can locate the file again from
the pane.

When Collabora Online opens a presentation, it asks Nextcloud for the files its slides name
with a WOPI request, `POST /wopi/files/<file id>/linkaccess`, authorized like any other WOPI
request of the user. Nextcloud answers with the file and a read only token of that user for
each link it can resolve, and with a status for each link it cannot: 404 when the user has no
such file, 403 when the user may not read it or it is not a presentation.

## How a presentation is added

1. Collabora Online sends the `UI_GetPermanentLink` message to the editor page. The page acts
   on it only when the document frame posted it and its `Endpoint` is on the Collabora Online
   server the frame was loaded from, because the entries it posts there carry access tokens
   of the user.
2. The page opens the file picker, filtered to presentations.
3. The page posts the picked file ids to `POST /apps/richdocuments/links`, with the WOPISrc of
   the open document, and gets one entry per file: its WOPISrc, a read only token of the user,
   its name and modification time, and its persistent link.
4. The page registers the entries with Collabora Online at the endpoint the message named,
   together with the nonce of the message. Collabora Online then shows the new entries in the
   pane of every user of the document.

The page can leave step 4 to Nextcloud by adding `accessToken`, the token of the user for the
open document, to the request of step 3. Nextcloud then posts the entries to
`/cool/links` of the Collabora Online server itself, authorized by that token instead of a
nonce, and answers with `registered: true`. The files are added to every view the user has of
the document. The page does this when it gets no answer from the endpoint, for example from a
Collabora Online server that does not answer the cross-origin preflight. The token must be one
of the logged in user for the document named by the WOPISrc, from a session that opened the
document from the files of the user and not from a share link, otherwise the answer is 403.
When Collabora Online refuses the entries, the answer is 502 with the status it gave.

An integration that embeds the editor can take over step 2 with
`FilesAppIntegration.registerHandler('addRemoteLinks', callback)`. The callback gets the mime
type filter, the persistent link when the user locates a missing source, a
`registerFiles(fileIds)` function that does steps 3 and 4, and a `registerFromServer(fileIds)`
function that leaves step 4 to Nextcloud.

The tokens for linked files expire like every other token, after `token_ttl` seconds. When
that happens in a long session, the pane shows the source as failed and "Look again" asks
Nextcloud for a fresh token.
