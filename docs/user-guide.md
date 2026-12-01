<!--
  SPDX-FileCopyrightText: 2026 VentumPhoenix
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Cold storage in the Files app

Your Nextcloud moves files nobody has opened for a long time to a second,
cheaper storage, a NAS: they are *cold*. You still see every file where it
was, with its name, size, date and shares, and you open it as always.

![A cold file in the file list, and the Cold storage tab](screenshots/files.png)

## How to tell

In the file list:

- a cloud with **Cold** next to a file: it is stored on the NAS
- a pin with **Kept local**: it is never moved to the NAS

Folders are never moved. You can always open them and see what is inside,
also while the NAS is offline.

## The Cold storage tab

Click **Cold** or **Kept local**, or open a file's details, and choose the
tab **Cold storage**. It shows:

- whether the file is **cold** (on the NAS) or **hot** (on this server)
- why a file is not moved, if it is not: its type or its size
- **Never move this file to cold storage**: tick it for files you need
  quickly or often. For a folder, it covers everything in it, also what you
  move or copy into it later. A cold file you tick is brought back.
- **Bring it back now**, for a cold file

You can only tick files you may change. Your administrator decides whether
the box is there at all.

## Opening a cold file

The first time, opening a cold file takes a moment longer: it comes from the
NAS. After that it is on this server again for a while. Thumbnails and the
picture viewer show cold pictures from their previews, without fetching
the original; downloading the picture fetches it.

## When the NAS is offline

You can browse, upload, edit and delete as usual. Cold files cannot be
opened until the NAS is back; you never get a broken file. While Nextcloud
knows the NAS is offline, the file list shows **Not available** instead of
**Cold**, and the Cold storage tab says so.

If you try to open a cold file anyway, Nextcloud tells you why: in a
notification (the bell at the top), and in the desktop client next to the
file. The browser itself often only says that the download failed. The
notification goes away by itself once the NAS is back: then try again. If
it lasts, contact your administrator.

Downloading a folder that holds cold files as a ZIP file is refused until
then, too.

## When a file cannot be opened at all

Rarely, the copy of a cold file on the NAS is missing or damaged. Nextcloud
then says so, and that you should contact your administrator; waiting does
not help. Your administrator has been told as well.
