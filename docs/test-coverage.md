<!--
  SPDX-FileCopyrightText: 2026 VentumPhoenix
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Test coverage

Every behaviour that [design.md](design.md) promises, and the test that proves
it. This is a working list: rows marked *missing* or *partial* are the work
left before nctier is tried on real data and before 0.1.0 leaves beta.

- **Status**: *covered* (a test proves it), *partial* (some of it is tested;
  the gap is named), *missing* (no test).
- **Priority** of the open rows:
  - **P1**: data safety, or a way out of a problem state. Must be covered
    before the app is tried on real data.
  - **P2**: documented behaviour that a user relies on.
  - **P3**: convenience, diagnostics, edge cases with no risk to data.

All 269 scenarios below are covered. The §14 table only refers back to
rows elsewhere and is not counted.

## Read this first

The integration tests run with settings that switch some safeguards off
(`tests/Integration/IntegrationTestCase.php`, `SETTINGS` and `tier()`):

| Setting in the tests | Default in production | Consequence |
|---|---|---|
| `settle_seconds = 0` | 15 minutes | the settle period (§5.4) is never exercised |
| `previews_before_tiering = no` | on | preview generation before tiering (§8.3) never runs |
| `min_free_mib = 0` | 10 GiB | the free-space check on recall (§7.3) never triggers |
| `RunOptions(force: true)` in `tier()`, `uploadOnly()`, `evictOnly()` | no force | mode and time window (§8.4) are skipped in almost every test |

Every row below that depends on one of these is listed as missing, even
where the surrounding feature is tested.

## Found while writing this list

These are not test gaps but mismatches between design and code or tests.
Fix them along with the tests.

1. **Resolved.** §6.3 claimed the sweep re-sparsifies dense placeholders.
   No code does that. §6.3 now says that they stay valid and use their full
   size on disk until recalled or deleted; re-sparsifying stays on the
   roadmap (§16).
2. **Resolved.** §7.3 step 2 said a corrupt download marks the object
   *suspect*, but `RecallService` only logged it. A complete read or
   download with the wrong hash now marks the object missing
   (`DamagedObjects`), which pauses tiering and GC like an audit finding.
3. **Resolved.** §15 claimed unit tests for "policy, settle logic" that did
   not exist. The time window is now a pure function with unit tests
   (`TimeWindowTest`); the policy as a whole is tested against a real
   instance (`PolicyTest`), the settle period in `EvictionTest`. §15 says
   so now. §8.4 also promised a dry-run breakdown per user and type that
   was never built; it is on the roadmap (§16) instead.
4. **Resolved.** `StoreContractTest::testGeneratedKeyPairCanLogIn` never
   logged in; it only checked the format of the keys. The test now installs
   the public key on the SFTP server and logs in with the private key
   alone.
5. **Resolved.** The restore tool and the manifest were tested
   separately. The end-to-end test that runs the tool on the app's own
   store showed two gaps: the manifest listed files overwritten since they
   were tiered (old content under the current name), and copies, old
   versions and trash bin items were never restored because the manifest
   has no entries for them. Both are fixed.
6. **Resolved.** `recall --all` only knew the index, which has no rows for
   copies, trash bin items and versions; they stayed cold. It now walks the
   home directories and confirms with a sweep that nothing is left.
7. **Wrong, checked by a test.** This said that index rows of deleted users
   are kept for ever. They are not: the sweep removes a row whose file id
   no longer exists, and only keeps rows of files that exist outside every
   home folder (`SweepCompletenessTest::testObjectsOfADeletedUserAreCollected`).
8. **Resolved, data loss.** The sweep skipped every top-level directory
   named `appdata_*`, so it never looked into the home of a user called,
   say, `appdata_tom`. Garbage collection deleted objects that copies in
   such a home still needed. Only `appdata_<instanceid>` is skipped now.
9. **Resolved.** §10.4 said the sweep rebuilds the index after a database
   restore; it only rebuilt the object table, and the tiering run skipped
   placeholders without index rows instead of indexing them as §7.1
   promised. The tiering run indexes them now.
10. **Resolved.** §7.2 says that over the cache budget the least recently
    used files go first; the code went by file id. It also counted rows of
    files deleted since the last sweep towards the budget.
11. **Resolved, database corruption.** Running the suite on SQLite showed
    that the sweep opened `nextcloud.db` while walking the data directory.
    Closing it released the sweeping process's own SQLite locks, and the
    database got corrupted by concurrent web requests. Files at the top of
    the data directory are no longer opened.
12. **Resolved.** The file list reads the state of a file from the index,
    which only nctier's own operations and the sweep updated. A copy of a
    cold file showed as hot until tiering found it, possibly for months; an
    overwritten cold file showed as cold until the next sweep. The index now
    follows copies, writes and restored versions at once.
13. **Resolved.** A ZIP download of a folder with cold files while the NAS
    was offline sent HTTP 200 and a broken ZIP file. It is refused with 503
    before it starts now.
14. **Resolved.** nctier was built and tested for Nextcloud 31 only, while
    32 to 35 had been released. Running the suite against 35 found that the
    SFTP store did not load (phpseclib 3 replaced phpseclib 2), that the Files
    app showed no marks and no tab (`@nextcloud/files` 4 from Nextcloud 33
    on), and that the self-test would throw once an administrator had
    switched server-side encryption (the setting became a typed value). In
    the tests it found a logout that left a user with an empty id, an
    internal API with new arguments, app config that the web server caches
    for three seconds, and OpenSSH's PerSourcePenalties blocking the test
    container. All are fixed, and CI tests every release from 31 to 35.

---

## §4 Placeholders

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Header round trip, HMAC, every header byte protected, truncated and forged headers rejected | covered | `PlaceholderFormatTest` | |
| Magic cannot occur in text; files below 64 KiB are never placeholders | covered | `PlaceholderFormatTest::testMagicCannotOccurInText`, `PlaceholderFileTest::testSmallFilesAreNeverPlaceholders` | |
| Placeholder is sparse and verified after creation | covered | `PlaceholderFileTest::testCreateTempProducesSparseVerifiedPlaceholder`, `LifecycleTest::testTieredFileReadsBackIdenticallyAndMetadataIsUnchanged` | |
| Dense byte-for-byte copy is still recognised | covered | `PlaceholderFileTest::testDenseCopyIsStillRecognised` | |
| Notice text explains the file | covered | `PlaceholderFormatTest::testHeaderIsSelfExplanatory` | |
| Damaged placeholder: reads fail, never raw bytes | covered | `FailureModesTest::testDamagedPlaceholderIsNeverServedAsContent` | |
| Damaged placeholder: GC suspended | covered | `GarbageCollectionTest::testDamagedPlaceholderSuspendsGarbageCollection` | |
| Damaged placeholder: administrators notified once, with its path; withdrawn once it is gone | covered | `NotificationsTest::testDamagedPlaceholderIsNotifiedWithItsPathUntilItIsGone` | |
| Forged placeholder (valid structure, wrong secret, another user's object key) uploaded by a user: never served, neither as the other user's content nor as raw bytes; recall refused | covered | `WrapperTest::testForgedPlaceholderPointingAtAnotherUsersObjectIsNeverServed` | |
| Permissions of the original are kept on the placeholder and after a recall | covered | `LifecycleTest::testPlaceholderKeepsThePermissionsOfTheOriginal` | |
| Temp names, long file names within limits | covered | `PlaceholderFileTest` | |

## §5 Remote stores

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Contract on local dir, SFTP with shell, SFTP without shell, S3: upload, verify, range reads, write once, changed source rejected, trash/restore/purge, listing, control files | covered | `StoreContractTest` | |
| Verification notices replaced remote content (SFTP without shell: size only, documented) | covered | `StoreContractTest::testVerifyNoticesReplacedContent` | |
| S3 multipart upload verified per part | covered | `StoreContractTest::testS3MultipartUploadIsVerifiedPerPart` | |
| Full pipeline over each real store | covered | `RemoteStorePipelineTest::testPipeline` | |
| SFTP host key mismatch stops all access | covered | `StoreContractTest::testSftpRefusesUnknownHostKey` | |
| SFTP key authentication with a generated key pair; a key that is not authorised is refused | covered | `StoreContractTest::testGeneratedKeyPairLogsInWithoutAPassword` | |
| Unreachable server is reported as unavailable | covered | `StoreContractTest::testUnreachableServersAreUnavailable` | |
| Wrong credentials (SFTP password or key, S3 secret) give a clear error and are not treated as "offline" | covered | `StoreContractTest::testWrongCredentialsAreNotMistakenForAnOfflineNas` | |
| SFTP connection drops in the middle of an upload (no object left) or a read (fails short, not taken for damage, next read works) | covered | `StoreContractTest::testSftpConnectionDropInTheMiddleOfATransfer` (dropping TCP proxy) | |
| SFTP with phpseclib 2 (Nextcloud 31) and phpseclib 3 (later), which throws where version 2 returned false: the whole contract, drops and wrong credentials behave the same | covered | `StoreContractTest`, `RemoteStorePipelineTest` on Nextcloud 31 and 35 | |
| SFTP reads with many requests in flight: byte for byte over several rounds, after a jump into the middle, and the connection works for other operations after a read that stopped early | covered | `StoreContractTest::testUploadVerifyAndRead` (2.5 MB, jump, then delete), `testSftpConnectionDropInTheMiddleOfATransfer` (3 MB read again after the drop), `RemoteStorePipelineTest::testPipeline` | |
| SFTP read that times out with requests outstanding: the connection is closed, and the next read on the same store connects anew (the SFTP subsystem started before the stream's own packets) and gets the bytes of its own file | covered | `StoreContractTest::testSftpReadAfterOneThatTimedOutGetsItsOwnBytes` (proxy that holds back the requests for longer than the timeout) | |
| S3 with TLS verification on: an untrusted certificate is refused as a configuration error, a CA imported into Nextcloud is honoured, verification can be switched off | covered | `StoreContractTest::testS3OverHttpsUsesNextcloudsTrustedCertificates` (Caddy with its own CA in front of RustFS) | |
| S3 buckets with SSE-KMS or SSE-C, whose ETag is no MD5: refused with the reason, not as a damaged upload; the object is deleted again | covered | `StoreContractTest::testS3BucketsThatReturnNoMd5AsETagAreRefusedWithTheReason` (answers of S3 simulated) | |
| SFTP verification setting forced to remote hash or read-back | covered | `StoreContractTest::testSftpVerificationModeCanBeForced` | |
| Foreign instance's marker refused | covered | `AdministrationTest::testStoreMarkerOfAnotherInstanceIsRefused` | |
| Non-empty directory without marker not adopted | covered | `AdministrationTest::testNonEmptyDirectoryIsNotAdopted` | |
| A new location can be initialised after a connection test, which leaves at most nctier's own empty directories | covered | `AdministrationTest::testANewSftpLocationCanBeInitialisedAfterAConnectionTest`, `testStoreEndpointsOfTheAdminPage` | |
| A location with nctier objects but no marker is not taken for a new store | covered | `AdministrationTest::testObjectsWithoutAMarkerAreNotTakenForANewStore` | |
| New empty store refused while cold files exist | covered | `AdministrationTest::testNewEmptyStoreIsRefusedWhileColdFilesExist` | |
| NAS moved: configuration points at the existing store again, marker matches, everything resumes | covered | `StoreOwnershipTest::testNasAtANewAddressIsTakenBackByItsMarker` | |
| Marker removed or changed on the NAS while in use: tiering and GC stop, `store-identity` problem, everything resumes once it matches again | covered | `StoreOwnershipTest::testChangedMarkerStopsTieringAndDeletion` | |
| Path traversal in object keys rejected | covered | `LocalDirStoreTest::testPathTraversalIsRejected` | |
| Directories nctier creates on an SFTP NAS are for the NAS user only (mode 700) | covered | `StoreContractTest::testSftpDirectoriesAreOnlyForTheNasUser` | |
| Listing more objects than fit on one page (1005): S3 lists in pages of 1000, an SFTP server sends a large directory in parts; every object is seen | covered | `StoreContractTest::testListingSeesMoreObjectsThanFitOnOnePage` (local, SFTP, S3) | |
| A NAS clock that is off by hours, either way, removes no temporary upload too early; every other time is Nextcloud's | covered | `StoreContractTest::testANasClockOffByHoursRemovesNoUploadTooEarly` (local, SFTP); the times of the settle period, the retention and the remote trash come from Nextcloud's clock and database (design §9.2) | |

## §6 Storage wrapper

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Wrapper active on home storages | covered | `LifecycleTest::testWrapperIsActiveOnHomeStorage` | |
| Wrapper on Local external storages | covered | `ExternalStorageTest` | |
| Shared mounts are not wrapped a second time; non-Local external storages are not wrapped | covered | `NextcloudFeaturesTest::testShareRecipientCopiesAColdFile`, `ExternalStorageTest::testCopyToANonLocalExternalStorageCarriesTheRealContent` | |
| Wrapper on group folders | covered | `GroupFolderTest` | |
| `fopen(r)` on a cold file streams verified content, records access, queues recall | covered | `LifecycleTest`, `WebDavTest::testSyncClientsSeeNoChangeThroughTheWholeLifecycle` | |
| `fopen(w)` and full overwrite replace the placeholder | covered | `LifecycleTest::testOverwriteReplacesPlaceholder`, `WebDavTest::testNasOfflineOverHttp` | |
| `fopen(x, x+)` on an existing cold file fails as on any file | covered | `WrapperTest::testExclusiveCreateOverAColdFileFailsLikeOverAnyFile` | |
| `fopen(a)` recalls first, then appends | covered | `LifecycleTest::testAppendToColdFileRecallsFirst` | |
| `fopen(r+, a, a+, c, c+)` recall first; a partial write never lands in a placeholder | covered | `WrapperTest::testWritesThatKeepTheExistingBytesBringTheContentBackFirst` | |
| `fopen(r+, a, a+, c, c+)` while the NAS is offline fails and leaves the placeholder unchanged | covered | `WrapperTest::testWritesThatKeepTheExistingBytesFailWhileTheNasIsOffline` | |
| `file_get_contents` verifies SHA-256 | covered | `FailureModesTest::testCorruptObjectIsNeverServedInFull` | |
| `hash` uses the stored checksums, other algorithms hash the stream | covered | `LifecycleTest::testHashOfColdFileUsesStoredChecksum` | |
| `getLocalFile` recalls and returns real content | covered | `LifecycleTest::testGetLocalFileReturnsRealContent` | |
| `getLocalFile` when the file cannot be brought back returns a verified temporary copy | covered | `RecallTest::testRecallNeedsFreeSpaceAndLeavesThePlaceholderAlone` | |
| Temporary copies from `getLocalFile` are cleaned up | covered | `LifecycleTest::testTemporaryCopyOfGetLocalFileIsCleanedUp` | |
| `copy` of a file is copy-on-write | covered | `NextcloudFeaturesTest::testCopyIsCopyOnWrite` | |
| `copy` of a folder with nested cold files | covered | `NextcloudFeaturesTest::testCopyOfFolderWithColdFiles` | |
| `copyFromStorage` from another Local-backed storage stays a sparse placeholder: into a Local external storage, from a share into the recipient's home | covered | `ExternalStorageTest`, `NextcloudFeaturesTest::testShareRecipientCopiesAColdFile` | |
| A cold file or a folder with cold files moved into a Local external storage on another mount, where `rename()` copies every byte: it stays sparse, keeps its time and file id, is cold in the file list at once, and nothing goes to the trash bin | covered | `ExternalStorageTest::testColdFilesMovedIntoAnExternalStorageOnAnotherMount` | |
| ... into a group folder: a valid placeholder, written byte for byte by the group folder's wrappers | covered | `GroupFolderTest::testColdFileCopiedIntoAGroupFolderStaysAPlaceholder` | |
| Copy of a cold file to a non-Local storage carries the real content (stream copy) | covered | `ExternalStorageTest::testCopyToANonLocalExternalStorageCarriesTheRealContent` | |
| `rename`/move keeps placeholder and file id | covered | `NextcloudFeaturesTest::testMoveKeepsPlaceholderAndFileId` | |
| `moveFromStorage` between users (`occ files:transfer-ownership`) keeps placeholders and objects | covered | `NextcloudFeaturesTest::testTransferOwnershipMovesColdFilesAsTheyAre` | |
| Versions: copy before overwrite, rollback | covered | `NextcloudFeaturesTest::testOverwriteKeepsOldContentAsVersionAndRollbackWorks` | |
| Trash bin: delete and restore | covered | `NextcloudFeaturesTest::testDeleteToTrashAndRestore` | |
| `View::fopen` failing does not remove the file-cache entry | covered | `FailureModesTest::testOfflineStoreFailsCleanlyAndKeepsEverything` | |
| Dense copy of a placeholder (`Local::rename` across file systems) still serves and keeps its object | covered | `LifecycleTest::testDenseCopyOfAPlaceholderIsServedAndKeepsItsObject` | |
| Hot path: no queries of nctier's tables when a hot file is read | covered | `LifecycleTest::testReadingAHotFileAsksNctierNothing` | |

## §7 Lifecycle

### Upload (HOT → CACHED)

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Symlinks and hard links (link count > 1) are skipped | covered | `UploadTest::testFileWithHardLinksIsLeftAlone`, `testSymlinkInTheDataDirectoryIsNeverReplaced` | |
| File whose size or mtime differs from the file cache is skipped until it is scanned | covered | `UploadTest::testFileChangedBehindNextcloudsBackWaitsForAScan` | |
| File that already is a placeholder: index repaired, no second upload | covered | `UploadTest::testColdFileWithoutAnIndexRowIsIndexedAgainNotUploaded` | |
| Remote verification fails: object deleted, file stays HOT, run continues | covered | `UploadTest::testUploadThatFailsVerificationIsRemovedAndTheRunGoesOn` | |
| File changes during upload (while transferred, or right after): object deleted, file stays HOT | covered | `UploadTest::testFileChangedWhileItIsUploadedStaysLocalAndLeavesNothingOnTheNas` | |
| Crash after upload: object stays *uploading* and is removed by housekeeping after 24 h, not before | covered | `UploadTest::testAbandonedUploadIsRemovedAfterADay` | |

### Eviction (CACHED → COLD)

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| No eviction before the settle period has passed; re-verified right before the swap | covered | `EvictionTest::testNothingIsReplacedBeforeTheUploadHasSettled` | |
| Object deleted, truncated or with wrong bytes at re-verification: file back to HOT, object marked missing, health problem, tiering paused; way out with `--forget-lost` | covered | `EvictionTest::testUploadLostDuringTheSettlePeriodKeepsTheFileLocal` | |
| File changed (size or mtime) since upload: back to HOT | covered | `FailureModesTest::testFileChangedAfterUploadStaysLocal` | |
| Same size and mtime but different content: the SHA-256 check catches it, the next run uploads the new content | covered | `EvictionTest::testContentChangedWithoutChangingSizeOrMtimeStaysLocal` | |
| File held open (locked) by somebody: eviction skips it this run, the reader gets every byte | covered | `ConcurrencyTest::testEvictionSkipsAFileThatIsBeingRead` | |
| Writer bypassing locks during the swap: its write is put back from the open handle, the file is hot again | covered | `ConcurrencyTest::testWriteAroundTheSwapByAWriterThatIgnoresLocksIsKept` | |
| Crash at `evict.temp_created`, `evict.before_rename`, `evict.after_rename` | covered | `FailureModesTest::testCrashBeforeSwapLeavesOriginal`, `testCrashAfterSwapIsCompletedLater` | |
| Stale `.part` files older than 24 h removed by the sweep, younger ones kept | covered | `ConcurrencyTest::testSweepRemovesStaleTemporaryFilesButNeverRestoredContent` | |
| `.nctier-restore-*` files are never removed automatically, but reported by the sweep and the health check | covered | `ConcurrencyTest::testSweepRemovesStaleTemporaryFilesButNeverRestoredContent`, `PlaceholderFileTest::testRestoredContentIsToldApartFromTemporaryFiles` | |
| Eviction after the cache TTL, reusing the remote copy | covered | `LifecycleTest::testRecallAndEvictAgainWithoutNewUpload` | |
| Over the cache budget: least recently used first; only files that still exist count | covered | `LifecycleTest::testOverTheCacheBudgetTheLeastRecentlyUsedLeaveFirst` | |

### Recall (COLD → CACHED)

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Recall restores exact content, metadata unchanged | covered | `LifecycleTest::testRecallAndEvictAgainWithoutNewUpload` | |
| Not enough free space: recall refused, placeholder intact, `disk-low` problem, appends refused, reads keep working | covered | `RecallTest::testRecallNeedsFreeSpaceAndLeavesThePlaceholderAlone` | |
| Cache budget exhausted: background recall skipped, file still readable | covered | `RecallTest::testOverTheCacheBudgetFilesAreReadButNotBroughtBack` | |
| Corrupt download: aborted, placeholder intact, no temp file | covered | `FailureModesTest::testCorruptObjectIsNeverServedInFull` | |
| Damaged object found by a recall or a full read: marked missing, health problem, tiering paused, audit names the file; repaired from a snapshot, everything resumes | covered | `RecallTest::testDamagedObjectPausesTieringUntilItIsRepaired` | |
| Opening a cold file whose object the NAS does not have: the user is told to contact the administrator, without `Retry-After`; the object is marked missing, administrators are notified | covered | `WebDavTest::testAColdFileWhoseObjectIsMissingSaysSoAndTellsTheAdministrators` | |
| A download that ends early is not treated as damage | covered | `ObjectReadStreamTest::testTruncatedObjectFails` | |
| File overwritten, or replaced by another cold file, during the download: recall aborts, what is there now is kept | covered | `RecallTest::testFileChangedDuringTheDownloadIsLeftAlone` | |
| Crash at `recall.downloaded`, `recall.after_rename` | covered | `FailureModesTest::testCrashDuringRecallLeavesPlaceholder`, `ModelBasedTest` | |
| Recall queue: retries with growing delays, entries survive an offline NAS | covered | `RecallTest::testQueuedRecallsWaitWhileTheNasIsOffline` | |
| `recall_on_access = no`: reading does not queue a recall | covered | `WebDavTest::testReadingQueuesNoRecallWhenRecallOnAccessIsOff` | |
| Moving a file to the NAS, reading it and bringing it back stream it: memory does not grow with its size (96 MiB, less than 24 MiB more memory) | covered | `LifecycleTest::testTransfersDoNotHoldTheFileInMemory` | |

## §8 Policy

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Web and WebDAV reads record an access | covered | `WebDavTest::testDownloadRecordsAnAccess` | |
| CLI and cron reads are not counted as access | covered | `PolicyTest::testReadsOnTheCommandLineDoNotCountAsAccess` | |
| Access written at most once per file per day | covered | `WebDavTest::testRepeatedDownloadsAreRecordedOnceADay` | |
| Filesystem atime option | covered | `PolicyTest::testFileSystemAccessTimeCountsWhenEnabled` | |
| Reads of deleted files are forgotten daily, also without a store | covered | `PolicyTest::testReadsOfDeletedFilesAreForgotten` | |
| MIME filter, minimum size, minimum age | covered | `LifecycleTest::testSmallAndRecentAndOtherTypesStayLocal` | |
| Minimum size can never be set below 64 KiB | covered | `PolicyTest::testMinimumSizeIsNeverBelow64KiB` | |
| Recently modified but long unread, and the reverse: neither is a candidate | covered | `PolicyTest::testARecentReadOrARecentChangeKeepsAFileHot` | |
| Exclusions by user, group, path pattern; included groups | covered | `PolicyTest::testUsersGroupsAndPathsCanBeExcluded` | |
| Path patterns: a folder covers everything in it, `*` and `?` also match across folders, as the admin page explains | covered | `PolicyTest::testPathPatternsAsTheAdminPageExplainsThem` | |
| Only `files/` in home folders is a source, never `files_trashbin`, `files_versions` (`uploads` and app data follow from the same rule) | covered | `UploadTest::testTrashBinAndVersionsAreNeverTiered` | |
| Pagination over more files than one page | covered | `PolicyTest::testMoreCandidatesThanFitOnOnePage` | |
| A whole page of files in a folder kept local (or excluded) does not end the search; the files after it move | covered | `PolicyTest::testAPageOfFilesThatAreLeftOutDoesNotEndTheSearch` | |
| Previews are generated before tiering and served while the NAS is offline; without them the original would be needed | covered | `PolicyTest::testPreviewsMadeBeforeTieringAreShownWhileTheNasIsOffline` | |
| Mode `off`: nothing runs, not the background job either; `--force` still can | covered | `PolicyTest::testModeOffRunsNothingUnlessAnAdministratorForcesIt` | |
| Mode `dry-run`: real runs and the background job change nothing, dry runs report | covered | `PolicyTest::testDryRunModeOnlyReports` | |
| Dry-run report: number of files, bytes, largest files first | covered | `PolicyTest::testDryRunModeOnlyReports` | |
| Time window, including one across midnight, in the configured time zone | covered | `TimeWindowTest`, `PolicyTest::testTieringOnlyRunsInsideTheTimeWindow` | |
| Upload and download bandwidth limits applied to real transfers | covered | `UploadTest::testBandwidthLimitsAreHonoured` | |
| Maximum bytes per run; `--max-files`, `--max-bytes`, `--user` | covered | `PolicyTest::testLimitsPerRun` | |
| A file larger than the maximum per run goes on its own and does not block the files after it | covered | `PolicyTest::testAFileLargerThanTheBudgetOfARunDoesNotBlockTheOthers` | |
| Self-test refuses tiering with server-side encryption | covered | `EnvironmentChecksTest::testServerSideEncryptionIsRefused`, `testTieringStopsWhileServerSideEncryptionIsEnabled` | |
| Self-test refuses tiering without sparse-file support | covered | `EnvironmentChecksTest::testFileSystemWithoutSparseFilesIsRefused` (mocked allocation) | |
| Self-test refuses object storage as primary storage | covered | `EnvironmentChecksTest::testObjectStorageAsPrimaryStorageIsRefused` (mocked configuration) | |
| Self-test refuses an unwritable data directory | covered | `EnvironmentChecksTest::testUnwritableDataDirectoryIsRefused` | |
| Self-test warnings: no system cron, file locking off, no distributed cache | covered | `EnvironmentChecksTest::testWeakerSetupsOnlyWarn` | |
| The admin page refuses to switch to Active while the environment check reports an error, and accepts the same switch once the error is gone | covered | `EnvironmentChecksTest::testTheAdminPageRefusesToActivateWhileTheEnvironmentCheckReportsErrors` | |
| `--force` skips mode and time window but never the safety checks | covered | `GarbageCollectionTest::testTieringPausesWhileObjectsAreMissing` | |

## §8.5 What users see, and keeping files local

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| By default pictures, videos, archives and disk images move; audio, documents and software only when chosen | covered | `FileTypesTest::testTheDefaultIsTheStorageHogs`, `PolicyTest::testByDefaultTheStorageHogsMove` | |
| File types as MIME types, groups (`image/*`) and file name endings (`*.iso`) for formats Nextcloud has no MIME type for | covered | `FileTypesTest`, `PolicyTest::testByDefaultTheStorageHogsMove` | |
| Folder listings carry the state of every file (hot, cached, cold) and whether it is kept local, in one query per folder; folders are always hot | covered | `KeepLocalTest::testFolderListingsCarryTheStateOfEveryFile` | |
| A copy of a cold file, alone or in a folder, is cold in the file list at once | covered | `KeepLocalTest::testCopiesOfColdFilesAreColdInTheFileListAtOnce` | |
| An overwritten cold file is hot in the file list at once (PUT, chunked upload, a share recipient saving it); restoring its cold version makes it cold again | covered | `KeepLocalTest::testAnOverwrittenColdFileIsHotInTheFileListAtOnce`, `WebDavTest::testChunkedUploadOverAColdFile`, `testShareRecipientSavesASharedColdFile` | |
| Thumbnails and the viewer show a cold picture from its preview: it stays cold, the preview is no use of it and works offline once made; downloading it brings it back; a folder called "Preview" is no preview route | covered | `WebDavTest::testPreviewsOfColdPicturesLeaveThemCold`, `RequestKindTest` | |
| A file kept local is never moved; once it is no longer kept local, it moves | covered | `KeepLocalTest::testAFileKeptLocalIsNeverMovedToColdStorage` | |
| A file kept local while its eviction runs stays local: the eviction checks again under the file's lock, just before the swap | covered | `KeepLocalTest::testAFileKeptLocalDuringAnEvictionStaysLocal` | |
| A folder kept local covers everything below it, and only that (`Keep` does not cover `Keeper`) | covered | `KeepLocalTest::testAFolderKeptLocalKeepsEverythingInsideLocal`, `PinRepositoryTest` | |
| The root of an external storage (path '' in its storage) is a folder like any other: a ZIP download of it is checked for cold files, and keeping it local covers and brings back the files in it | covered | `ExternalStorageTest::testTheRootOfAnExternalStorageIsAFolderLikeAnyOther`, `PinRepositoryTest` | |
| Keeping a cold file local brings it back, over the cache budget, for good | covered | `KeepLocalTest::testKeepingAColdFileLocalBringsItBackForGood` | |
| Keeping a folder local brings back the cold files in it | covered | `KeepLocalTest::testKeepingAFolderLocalBringsBackTheColdFilesInIt` | |
| Kept local survives renaming the folder and moving the file | covered | `KeepLocalTest::testKeptLocalFollowsRenamesAndMoves` | |
| A cold file moved, copied or restored from the trash bin into a folder kept local comes back; the original of a copy stays cold | covered | `KeepLocalTest::testColdFilesThatArriveInAFolderKeptLocalComeBack` | |
| A cold version restored in a folder kept local comes back | covered | `KeepLocalTest::testARestoredColdVersionInAFolderKeptLocalComesBack` | |
| Files kept local but cold all the same come back with the daily housekeeping | covered | `KeepLocalTest::testKeptLocalFilesThatAreStillColdComeBackDaily` | |
| Sidebar API: state, why a file is not moved, keep local, bring back | covered | `KeepLocalTest::testTheSidebarApiShowsTheStateAndKeepsFilesLocal` | |
| Only users who may change a file keep it local; other users' files are not even visible; administrators can switch it off; the sidebar says why, in the user's language | covered | `KeepLocalTest::testOnlyUsersWhoMayChangeAFileKeepItLocal` | |
| Pins of deleted files are removed | covered | `KeepLocalTest::testPinsOfDeletedFilesAreForgotten` | |
| The Files app loads the script | covered | `KeepLocalTest::testTheFilesAppLoadsTheColdStorageScript` | |
| In a browser: the file list marks cold files and files kept local; the sidebar tab shows the state, keeps a cold file local, and says why a file is not moved | covered | `tests/e2e/ui.spec.mjs` (`dev/test-e2e.sh`), on Nextcloud 31 and 35 | |

## §9 References and garbage collection

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Two complete sweeps before trashing; trash, then purge | covered | `GarbageCollectionTest::testObjectOfDeletedFileIsTrashedOnlyAfterTwoSweepsThenPurged` | |
| References from files, trash bin, versions, copies are never trashed | covered | `GarbageCollectionTest::testReferencedObjectsAreNeverTrashed` | |
| A recalled (cached) file keeps its object | covered | `GarbageCollectionTest::testRecalledCopyKeepsItsObject` | |
| Retention period respected | covered | `GarbageCollectionTest::testRetentionPeriodIsRespected` | |
| Every condition of the deletion rule is necessary | covered | `GcPolicyTest` | |
| Placeholder restored from a backup brings its trashed object back | covered | `GarbageCollectionTest::testPlaceholderRestoredFromBackupBringsItsObjectBack` | |
| ... and the restore is logged and recorded in the event log | covered | `GarbageCollectionTest::testPlaceholderRestoredFromBackupBringsItsObjectBack` | |
| A collection that stopped after moving an object to the remote trash: the next one finds it in the trash of its day, and a placeholder that turns up brings it back | covered | `GarbageCollectionTest::testTrashingInterruptedAfterTheMoveIsCompletedAndCanBeUndone` (fault point `gc.trashed`) | |
| A collection that stopped before the move: the audit knows the object, the next collection takes it as present again | covered | `GarbageCollectionTest::testTrashingInterruptedBeforeTheMoveIsUndone` | |
| Sweep incomplete when a directory cannot be read: no deletion | covered | `SweepCompletenessTest::testUnreadableDirectoryMakesTheSweepIncomplete` | |
| Sweep incomplete when the location of a storage cannot be determined | covered | `SweepCompletenessTest::testStorageOfUnknownLocationMakesTheSweepIncomplete` | |
| COLD row whose placeholder still exists but the sweep missed its location: sweep incomplete | covered | `SweepCompletenessTest::testPlaceholderTheWalkMissedMakesTheSweepIncomplete` (fault point) | |
| COLD row of a file nctier cannot read (a storage not of type Local): kept, object stays referenced | covered | `SweepCompletenessTest::testIndexRowOfAFileNctierCannotReadKeepsItsObject` | |
| COLD row of a file in another storage of type Local: checked, and removed when the file is no placeholder for the object | covered | `SweepCompletenessTest::testIndexRowOfAFileInAnotherLocalStorageIsChecked`, `GroupFolderTest::testAColdCopyInAGroupFolderOverwrittenOutsideNextcloudIsHotAfterTheSweep` | |
| Sweep covers custom home paths outside the data directory | covered | `SweepCompletenessTest::testHomeOutsideTheDataDirectoryIsSwept` (mocked user backend) | |
| Sweep covers Local external storage roots | covered | `ExternalStorageTest` | |
| Sweep follows symlinks with `localstorage.allowsymlinks`, with loop protection; a link that leads nowhere is passed by | covered | `SweepCompletenessTest::testSweepFollowsSymlinksWhenNextcloudDoesAndSurvivesLoops` | |
| Sweep skips Nextcloud's own `appdata_<instanceid>` only; a user called `appdata_*` is swept | covered | `SweepCompletenessTest::testHomeOfAUserNamedLikeAppDataIsSwept` | |
| Sweep never opens files at the top of the data directory (the SQLite database) | covered | `SweepCompletenessTest::testFilesAtTheTopOfTheDataDirectoryAreNeverOpened`, and the whole suite on SQLite | |
| Lost database rows rebuilt by the sweep, nothing deleted afterwards | covered | `GarbageCollectionTest::testLostDatabaseRowsAreRebuiltBySweep` | |
| A copy-on-write during GC, before or while the object is trashed, wins: the object stays or comes straight back | covered | `ConcurrencyTest::testCopyMadeWhileGarbageCollectionTrashesTheObjectWins` | |
| Same-second events are treated as "keep", also in the conditional update that starts trashing | covered | `GcPolicyTest`, `GarbageCollectionTest::testReferenceInTheSameSecondKeepsTheObject` | |
| User deleted: their objects are collected after retention, nobody else's | covered | `SweepCompletenessTest::testObjectsOfADeletedUserAreCollected` | |
| Audit: missing object suspends GC and tiering; found again resumes | covered | `GarbageCollectionTest::testAuditFindsMissingObjectsAndSuspendsGarbageCollection`, `testTieringPausesWhileObjectsAreMissing` | |
| Audit: object with the wrong size is treated as missing | covered | `SweepCompletenessTest::testAuditTreatsAnObjectOfTheWrongSizeAsMissing` | |
| Audit: a missing object counts as found again only if it verifies (size, and hash where the store can compute it) | covered | `EvictionTest::testUploadLostDuringTheSettlePeriodKeepsTheFileLocal` ("same size, different bytes") | |
| Audit: where the store neither hashes an object nor lists its MD5 (SFTP without a shell, S3 for objects uploaded in parts), a missing object is read back before it counts as found again | covered | `RemoteStorePipelineTest::testAnObjectMissingForItsContentComesBackOnlyWithTheRightContent` | |
| Audit: unknown objects on the store are reported, never deleted | covered | `SweepCompletenessTest::testAuditReportsUnknownObjectsAndNeverDeletesThem` | |
| Audit: other content of the right size is found without a download (S3 by the MD5 in the listing; SFTP with a shell and local directories by a hash on the store) and counts as missing | covered | `GarbageCollectionTest::testAuditFindsOtherContentOfTheSameSize`, `RemoteStorePipelineTest::testAuditFindsOtherContentOfTheSameSizeOnTheNas` | |
| Audit: content checks take the objects never checked, then those checked longest ago, first | covered | `GarbageCollectionTest::testContentChecksTakeTheLongestUncheckedFirst` | |
| Audit: an object uploaded while the store is listed is no loss | covered | `GarbageCollectionTest::testAnUploadWhileTheStoreIsListedIsNoLoss` | |
| Audit: an object collected while its content is checked is no loss | covered | `GarbageCollectionTest::testAnObjectCollectedWhileItsContentIsCheckedIsNoLoss` | |
| A hash the NAS does not compute (too slow, a file it cannot read) is no damage: the audit does not mark the object missing, the eviction keeps the file local, both try again later | covered | `RemoteStorePipelineTest::testAnObjectTheNasDoesNotHashIsNotTakenForDamaged` (object made unreadable on the NAS) | |
| The same for an object in a local store directory that cannot be read just now | covered | `GarbageCollectionTest::testAnObjectTheStoreCannotReadIsNotTakenForDamaged` | |
| Audit names the affected files | covered | `GarbageCollectionTest::testLostObjectIsForgottenOnlyOnceNothingRefersToIt` | |
| `--forget-lost` only once nothing refers to the object | covered | `GarbageCollectionTest::testLostObjectIsForgottenOnlyOnceNothingRefersToIt` | |
| Clone detected by heartbeat: GC suspended | covered | `GarbageCollectionTest::testSecondInstanceWithSameIdentitySuspendsGarbageCollection` | |
| `nctier:sweep --confirm-instance` resolves a false clone alarm | covered | `StoreOwnershipTest::testConfirmInstanceEndsAFalseCloneAlarm` | |
| Read-only store: no uploads, no GC, no heartbeat, no manifest, no test object; the store stays byte for byte the same while files are read and recalled | covered | `StoreOwnershipTest::testReadOnlyStoreIsNeverWrittenTo` | |
| "Never delete": GC never trashes or purges, but still restores from the remote trash | covered | `StoreOwnershipTest::testNeverDeleteKeepsEveryObjectButStillRestores` | |
| Remote trash on S3 is copy plus delete | covered | `StoreContractTest::testTrashRestoreAndPurge` | |

## §10 Operations

### NAS offline

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Browse, upload, edit, delete keep working; cold files 503; never placeholder bytes | covered | `WebDavTest::testNasOfflineOverHttp`, `FailureModesTest::testOfflineStoreFailsCleanlyAndKeepsEverything` | |
| Content edited away or deleted while offline is kept as version or trash item | covered | `WebDavTest::testNasOfflineOverHttp` | |
| Previews of tiered photos while offline | covered | `PolicyTest::testPreviewsMadeBeforeTieringAreShownWhileTheNasIsOffline` | |
| Browsing a folder of cold files, restoring a cold file from the trash bin and restoring a cold version work offline and show the right state; the content waits for the NAS | covered | `WebDavTest::testBrowsingAndRestoringNeedNoNas` | |
| A ZIP download with cold files while offline is refused with 503 and a message before it starts (also `?accept=zip` of the Files app), never a broken ZIP file; folders and selections without cold files download as always | covered | `WebDavTest::testZipDownloadWhileTheNasIsOfflineFailsBeforeItStarts` | |
| Tiering, recall, eviction, GC pause and resume | covered | `FailureModesTest::testEverythingThatNeedsTheNasPausesAndResumes` | |
| Circuit breaker fails fast and closes again after a successful health check | covered | `FailureModesTest::testCircuitBreakerOpensOnFailureAndClosesWhenTheNasAnswers` | |
| The NAS goes away in the middle of a run: uploads and evictions stop at the first file that finds it gone and open the breaker | covered | `FailureModesTest::testARunStopsWhenTheNasGoesAwayInTheMiddle` | |
| Offline longer than 30 minutes: administrators notified, not before; withdrawn once back | covered | `NotificationsTest::testOfflineNasIsNotifiedOnlyWhenItStaysOffline` | |
| A cold file that cannot be read: 503 with a message that says why and what to do, `Retry-After`; a HEAD request is answered as always | covered | `WebDavTest::testNasOfflineOverHttp` | |
| The message in the user's language, also while the breaker is open; no error logged for the downloads, the outage logged once when it starts and once when it ends | covered | `WebDavTest::testAColdFileThatCannotBeOpenedSaysWhyInTheLanguageOfTheUser` | |
| A user whose cold files did not open is notified once, however many fail, with a link to the first; withdrawn once the NAS is back | covered | `NotificationsTest::testAUserWhoseColdFileDidNotOpenIsToldOnceUntilTheNasIsBack` | |
| The notification says what happened and what to do, in the user's language, also for a ZIP download and a missing object | covered | `NotificationsTest::testTheUserIsToldWhatHappenedAndWhatToDo` | |
| While the NAS is known to be offline, the Files app marks cold files as not available and the sidebar says why; back to normal once it is | covered | `WebDavTest::testTheFilesAppShowsWhileTheNasCannotBeReached`, `tests/e2e/ui.spec.mjs` ("cold files are marked as not available …") | |
| A public link to a cold file while the NAS is offline: 503 with the message, without the administrator; the attempt uses up none of the link's downloads (`files_downloadlimit`) | covered | `WebDavTest::testAPublicLinkToAColdFileSaysWhyWhileTheNasIsOffline` | |
| The outage is recorded until a health check, or a cold file that opens, finds the NAS again | covered | `FailureModesTest::testCircuitBreakerOpensOnFailureAndClosesWhenTheNasAnswers`, `testAColdFileThatOpensEndsTheOutage` | |

### Background jobs and notifications

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Each job runs and does its work | covered | `AdministrationTest::testBackgroundJobsRun` | |
| Lease: two overlapping runs of the same job never work at once, also across processes; an expired lease is taken over | covered | `ConcurrencyTest::testOverlappingRunsOfTheSameJobNeverWorkAtOnce` | |
| Maintenance schedule: sweep and audit weekly, manifest daily | covered | `AdministrationTest::testMaintenanceSweepsAndAuditsWeeklyAndWritesTheManifestDaily` | |
| Each problem creates a notification for administrators, once | covered | `NotificationsTest` end to end for damaged placeholders and an offline NAS; the other problems go through the same path and are asserted as health problems in their own tests | |
| Notification withdrawn once the problem is resolved | covered | `NotificationsTest` | |
| Notification shown with its message and a link to the admin page | covered | `NotificationsTest::testNotificationIsShownWithItsMessageAndALinkToTheAdminPage` | |

### Commands (`occ`)

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| `nctier:status`, also `--output=json`, with the problems that need attention | covered | `CommandsTest::testStatusShowsStoreFilesAndProblems` | |
| `nctier:store:configure`: secrets never printed, `--keep`, unknown types refused | covered | `CommandsTest::testStoreConfigureSavesWithoutShowingSecretsAndKeepsWhatIsNotGiven` | |
| `nctier:store:configure`: secrets from a file or standard input, not both ways at once; a secret on the command line is pointed out | covered | `CommandsTest::testStoreConfigureReadsSecretsFromFiles` | |
| `nctier:store:test` | covered | `CommandsTest::testStoreTestMakesARoundTrip` | |
| `nctier:store:init`, `--adopt` after a lost configuration; never another instance's store | covered | `StoreOwnershipTest::testStoreIsAdoptedAfterTheConfigurationWasLost`, `testAdoptNeverTakesOverTheStoreOfAnotherInstance`, `testNasAtANewAddressIsTakenBackByItsMarker` | |
| `nctier:tier` with `--dry-run`, `--force`, `--user`, `--max-files`, `--uploads-only`; not run when switched off | covered | `CommandsTest::testTierCommandOptions` (`--max-bytes` at run level in `PolicyTest`) | |
| `nctier:evict` | covered | `CommandsTest::testTierCommandOptions` | |
| `nctier:recall <path>`, `--file-id`, unknown paths refused | covered | `CommandsTest::testRecallByPathAndByFileId` | |
| `nctier:recall --all`, refused without enough free space (minimum free space included), changing nothing | covered | `RemovalTest::testRecallAllRefusesWhenTheDiskCannotHoldEverything` | |
| `nctier:inspect` | covered | `CommandsTest::testInspectShowsWhatAFileIs` | |
| `nctier:sweep --gc`, `--confirm-instance` | covered | `StoreOwnershipTest::testConfirmInstanceEndsAFalseCloneAlarm`, `testReadOnlyStoreIsNeverWrittenTo` | |
| `nctier:sweep --gc --dry-run` reports and changes nothing | covered | `CommandsTest::testSweepDryRunReportsWithoutDeleting` | |
| `nctier:audit`, `--forget-lost`: affected files and the way out are printed, exit codes | covered | `CommandsTest::testAuditNamesTheAffectedFilesAndTheWayOut` | |

### Disaster recovery and removing the app

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Database lost: sweep rebuilds index and object table | covered | `GarbageCollectionTest::testLostDatabaseRowsAreRebuiltBySweep`, `FailureModesTest::testLostDatabaseIndexIsHarmless` | |
| Daily manifest lists cold files with key and hash | covered | `AdministrationTest::testManifestListsColdFiles` | |
| ... and copies of cold files under their own names: their index row has the time on disk, as Nextcloud records it, also for copies made byte for byte into a group folder | covered | `AdministrationTest::testManifestListsCopiesOfColdFiles`, `GroupFolderTest::testColdFileCopiedIntoAGroupFolderStaysAPlaceholder` | |
| Restore tool: verified restore, trash lookup, corrupt and missing objects, path escapes, foreign directory; objects the manifest does not name restored under `_unlisted/`, verified and kept inside the output | covered | `tools/test_nctier_restore.py` | |
| Restore tool: an object key that is not nctier's (a manipulated manifest) is refused, so no file outside the store is copied | covered | `tools/test_nctier_restore.py` (`test_keys_cannot_name_files_outside_the_store`) | |
| Restore tool run on the app's own store and manifest, end to end: cold files at their paths with mtime, a copy whose original is gone under its own name, changed files left out, old versions under `_unlisted/`; names with emoji and URL characters, and one a Mac sends decomposed, come back once, under the name Nextcloud keeps | covered | `DisasterRecoveryTest::testRestoreToolRebuildsColdFilesFromWhatTheAppWroteToTheNas` | |
| Manifest on S3 and SFTP stores | covered | `RemoteStorePipelineTest::testPipeline` | |
| `recall --all` brings every file back, including copies, trash bin and versions, switches tiering off, confirms with a sweep | covered | `RemovalTest::testRecallAllBringsBackEveryFileIncludingTrashBinAndVersions` | |
| `recall --all` brings back placeholders in external storages of type Local too | covered | `ExternalStorageTest::testRecallAllBringsBackColdFilesInExternalStorages` | |
| `recall --all` follows symbolic links where Nextcloud and the sweep do (`localstorage.allowsymlinks`), also out of every home folder, and brings back each file once; a link that leads nowhere is passed by | covered | `RemovalTest::testRecallAllFollowsSymbolicLinksWhereNextcloudDoes` | |
| App disabled with cold files: notice instead of content, listing unchanged, `files:scan` keeps everything, shares and tags too | covered | `WebDavTest::testDisablingTheAppWithColdFilesLosesNothing` | |
| App enabled again: cold files open again | covered | `WebDavTest::testDisablingTheAppWithColdFilesLosesNothing` | |

## Admin page and API

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| `status`, `saveSettings` validation, `saveStore` keeps and masks secrets and keeps options the page has no field for (a timeout set with occ) | covered | `AdministrationTest::testAdminEndpoints` | |
| `testStore`, `hostKey`, `keyPair`, `initStore`, `dryRun` endpoints | covered | `AdministrationTest::testStoreEndpointsOfTheAdminPage` | |
| A non-admin user gets 403 from every endpoint, nothing changes, and without a login nothing is answered | covered | `WebDavTest::testAdminApiIsForAdministratorsOnly` | |
| Changes on the admin page go to Nextcloud's audit log (connection, settings, key pair), secrets only by name, nothing when nothing changed | covered | `AdministrationTest::testChangesOnTheAdminPageGoToTheAuditLog` | |
| Store credentials are stored encrypted, not in plain text | covered | `AdministrationTest::testStoreCredentialsAreEncryptedInTheDatabase` | |
| *Where the data is*: the user folders only on this server, on this server and on the NAS, and only on the NAS, to the byte; what nctier keeps on the NAS of the store in use; the disk of the data directory; in the browser the bar, its legend, the disk and the table | covered | `AdministrationTest::testTheAdminPageShowsWhereTheDataIs`, `tests/e2e/ui.spec.mjs` ("the admin page has a simple and an advanced view") | |
| Admin page in a browser: simple and advanced view, file types by category, saving, the connection test, the dry run | covered | `tests/e2e/ui.spec.mjs` (`dev/test-e2e.sh`), on Nextcloud 31 and 35 | |
| The admin page shows every switch as it is in effect, a default included | covered | `AdministrationTest::testTheAdminPageShowsEverySwitchAsItIsInEffect`, `tests/e2e/ui.spec.mjs` | |
| Admin page in a browser: an SFTP server set up through the form, its host key detected, the connection tested (a location without the configured store's marker is reported), a key pair generated (it replaces the password, and a password typed in replaces the key), a new store refused while files are cold | covered | `tests/e2e/ui.spec.mjs` ("the admin page connects an SFTP server"), `AdministrationTest::testStoreEndpointsOfTheAdminPage` | |

## §13 Nextcloud features

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Sync clients see no change (ETag, size, mtime, file id of file and folders) | covered | `WebDavTest::testSyncClientsSeeNoChangeThroughTheWholeLifecycle` | |
| A full `files:scan` after an eviction gives folders a new ETag (directory mtime), never files | covered | documented in design §13; seen in `WebDavTest::testDisablingTheAppWithColdFilesLosesNothing` | |
| Range requests over HTTP | covered | `WebDavTest::testRangeRequestsOnColdFile` | |
| Downloading a folder as a ZIP file carries the real content of its cold files | covered | `WebDavTest::testZipDownloadOfAFolderWithColdFiles` | |
| WebDAV COPY and MOVE of cold files and folders over HTTP: copies are placeholders and read back right, moves keep the file id | covered | `KeepLocalTest::testCopiesOfColdFilesAreColdInTheFileListAtOnce`, `testColdFilesThatArriveInAFolderKeptLocalComeBack`, `testKeptLocalFollowsRenamesAndMoves` | |
| Shares and public links | covered | `WebDavTest::testSharesAndPublicLinksServeColdFiles` | |
| `occ files:scan` leaves cold files untouched | covered | `NextcloudFeaturesTest::testFilesScanLeavesColdFilesUntouched` | |
| Quota unchanged by tiering, and still enforced; a cold file comes back also with no quota left | covered | `WebDavTest::testQuotaIsUnchangedByTiering` | |
| Chunked upload (WebDAV chunking v2) over a cold file; the old content stays a version, no temporary file is left | covered | `WebDavTest::testChunkedUploadOverAColdFile` | |
| A share recipient writes to a shared cold file; the owner keeps the old content as a version | covered | `WebDavTest::testShareRecipientSavesASharedColdFile` | |
| Group folders serve placeholders that were moved there; the sweep keeps their objects; `recall --all` brings them back | covered | `GroupFolderTest::testColdFileMovedIntoAGroupFolderIsServedAndKeepsItsObject` | |
| A cold file in a group folder comes back when kept local, and then stays local (no eviction there) | covered | `GroupFolderTest::testAColdFileInAGroupFolderComesBackWhenKeptLocal` | |
| A cold file in a Local external storage comes back through the recall queue | covered | `ExternalStorageTest::testAColdFileInAnExternalStorageComesBackWhenAskedFor` | |
| Files flagged as encrypted (end-to-end, server-side left-overs) are never tiered | covered | `LifecycleTest::testFilesMarkedEncryptedAreNeverTiered` | |
| Server-side encryption enabled after files went cold: tiering stops, also with `--force`, the problem is shown, tiering resumes once it is off | covered | `EnvironmentChecksTest::testTieringStopsWhileServerSideEncryptionIsEnabled` (encryption flag only) | |
| ... and with the encryption app really enabled: cold files read, copy and keep their old content as a version; tiering stops; `recall --all` brings everything back, versions included. Old versions of files written before encryption cannot be read through Nextcloud, cold or not (Nextcloud flags them encrypted); their content stays intact | covered | `EncryptionTest` in an instance of its own (CI job `encryption`, Nextcloud 31 and 35) | |

## §14 Failure modes

Each row of the design's failure table, and where it is covered above.

| Failure | Status | Where |
|---|---|---|
| NAS power loss right after upload | covered | settle period and re-verification (§7 Eviction) |
| Upload corrupted in transit | covered | store contract, and the pipeline's cleanup (§7 Upload) |
| File modified during upload | covered | §7 Upload |
| Writer bypassing locks during commit | covered | §7 Eviction, Cross-cutting |
| Crash anywhere | covered | fault points in `FailureModesTest`, `ModelBasedTest` |
| Database restored or lost | covered | §10 Disaster recovery |
| App disabled | covered | §10 Removing the app |
| NAS object deleted externally | covered | §9 Audit |
| NAS object changed externally, same size | covered | §9 Audit, §7 (damaged object found by a recall or a full read) |
| Wrong or foreign store configured | covered | §5 |
| Instance cloned | covered | §9, including the way out (`--confirm-instance`) and read-only clones |
| Bug in reference tracking | covered | §9, `ModelBasedTest` |
| No sparse-file support | covered | §8 self-test |

## Cross-cutting

| Scenario | Status | Test or gap | Prio |
|---|---|---|---|
| Model-based random test of user and tiering operations with faults, lost index, NAS offline | covered | `ModelBasedTest` (one user, one process) | |
| Concurrency: a client uploads over WebDAV while the file is evicted, or downloads it while it is recalled (another process) | covered | `WebDavTest::testUploadDuringAnEvictionWins`, `testDownloadDuringARecallGetsTheRightBytes` | |
| Concurrency: GC while a copy-on-write creates a reference | covered | `ConcurrencyTest::testCopyMadeWhileGarbageCollectionTrashesTheObjectWins` | |
| Several users in the model test, with shares between them | covered | `ModelBasedTest` (a second user copies out of a share and deletes the copies) | |
| Files larger than 4 GiB: placeholder format, sparse placeholder, range reads and seeking past 32 bits | covered | `LargeFileTest` (no data moved); a full transfer is in "Manual checks" | |
| Many files: pagination, sweep duration and memory | covered | `PolicyTest::testMoreCandidatesThanFitOnOnePage`, `SweepCompletenessTest::testSweepOverThousandsOfPlaceholdersStaysSmall` (5000 sparse placeholders) | |
| Special file names: Unicode, spaces, quotes, very long names, through tier, copy, read, recall and sweep | covered | `LifecycleTest::testUnusualFileNamesGoThroughTheWholeLifecycle` | |
| PostgreSQL and SQLite as database | covered | the whole integration suite in CI (`dev/docker-compose.postgres.yml`, `dev/docker-compose.sqlite.yml`) | |
| Nextcloud 32, 33, 34 and 35: the whole integration suite; the browser tests on 31 and 35 (the Files app changed in 33) | covered | CI jobs `releases` and `e2e` (`NEXTCLOUD_IMAGE=nextcloud:<version>-apache`) | |
| Nextcloud's development branch, as an early warning | covered | CI job `nextcloud-master` (`dev/docker-compose.master.yml`), allowed to fail. A bug of Nextcloud itself that a test cannot avoid is worked around for exactly its error and shown as a warning of the job (trash items with old versions, nextcloud/server#54278) | |
| Without Redis (APCu only): database locking; the web server's breaker closes with the admin page's connection test | covered | the whole integration suite in CI (`dev/docker-compose.no-redis.yml`) | |
| Integration tests on PHP other than 8.3 | covered | the whole suite on Nextcloud 35, whose image runs PHP 8.5; unit tests run on 8.1–8.5 | |
| Upgrade from one nctier version to the next: migrations run, settings are kept, cold files stay cold and read back byte for byte, the Files app sees them cold, sweep and audit are clean | covered | `dev/test-upgrade.sh` from the published 0.1.0-beta.1 (CI job `upgrade`) | |

## Manual checks before real use

These cannot be proven in CI and should be done once on the real setup,
with a ZFS snapshot of the NAS dataset and an independent backup:

- TrueNAS over SFTP with key authentication; host key confirmation in the
  admin page
- start in dry-run mode, then tier one small folder of one user
- NAS switched off during the settle period, then on again
- network cut during a large upload and during a download
- a real photo library with Photos, Memories or Recognize installed
- desktop and mobile clients on a folder with cold files
- throughput over the real network, with and without bandwidth limits
- one video larger than 4 GiB through tiering, playback with seeking, and a
  recall
- `occ nctier:recall --all` and disabling the app, on a test instance
- initialising the store from the admin page, on the real NAS
- the Files app on a phone-sized screen, and with the sidebar open
