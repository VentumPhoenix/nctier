<?php
/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Two views of one page: "Simple" shows what most administrators need, with
 * defaults for the rest; "Advanced" also shows every other setting (the rows
 * marked data-level="advanced"). Both save the same forms.
 *
 * @var \OCP\IL10N $l
 */
?>
<div id="nctier-admin" class="section">
	<h2><?php p($l->t('Cold storage tiering')); ?> <span class="nctier-beta"><?php p($l->t('Beta')); ?></span></h2>
	<p class="settings-hint">
		<?php p($l->t('Keeps recently used files on this server and moves files that have not been opened for a long time to a NAS. Nextcloud and all clients keep seeing every file unchanged; folders and previews always stay on this server.')); ?>
	</p>
	<p class="nctier-warning">
		<strong><?php p($l->t('This is a beta version.')); ?></strong>
		<?php p($l->t('Use it only with data that has an independent backup, and keep snapshots of the NAS dataset. Update nctier before updating Nextcloud: if the app is disabled, cold files cannot be opened until it is enabled again.')); ?>
	</p>
	<p class="nctier-warning" id="nctier-removal">
		<?php print_unescaped(str_replace('{command}', '<code>occ nctier:recall --all</code>', \OCP\Util::sanitizeHTML($l->t('Before you disable or remove nctier, run {command}: it brings every cold file back to this server. Without nctier, cold files cannot be opened, and removing the app does not bring them back.')))); ?>
	</p>

	<div class="nctier-tabs" role="tablist" aria-label="<?php p($l->t('Settings view')); ?>">
		<button type="button" role="tab" id="nctier-tab-simple" data-view="simple" aria-selected="true"><?php p($l->t('Simple')); ?></button>
		<button type="button" role="tab" id="nctier-tab-advanced" data-view="advanced" aria-selected="false"><?php p($l->t('Advanced')); ?></button>
	</div>
	<p class="settings-hint" data-level="simple-only"><?php p($l->t('The most important settings. Everything else has sensible defaults; "Advanced" shows all of it.')); ?></p>

	<div id="nctier-usage" class="nctier-card nctier-usage" hidden></div>
	<div id="nctier-status" class="nctier-card" aria-live="polite"><?php p($l->t('Loading…')); ?></div>

	<h3><?php p($l->t('1. Cold storage')); ?></h3>
	<form id="nctier-store-form" class="nctier-form" autocomplete="off">
		<div class="nctier-row">
			<label><input type="radio" name="type" value="sftp" checked> <?php p($l->t('SFTP (recommended for TrueNAS)')); ?></label>
			<label><input type="radio" name="type" value="s3"> <?php p($l->t('S3-compatible')); ?></label>
			<label><input type="radio" name="type" value="local"> <?php p($l->t('Local directory (e.g. NFS mount)')); ?></label>
		</div>

		<fieldset data-type="sftp">
			<label><?php p($l->t('Host')); ?> <input type="text" name="host" placeholder="nas.example or 100.64.0.10"></label>
			<label data-level="advanced"><?php p($l->t('Port')); ?> <input type="number" name="port" value="22" min="1" max="65535"></label>
			<label><?php p($l->t('User')); ?> <input type="text" name="user"></label>
			<label><?php p($l->t('Directory on the NAS')); ?> <input type="text" name="root" placeholder="/mnt/tank/nctier"></label>
			<label><?php p($l->t('Password (leave empty to keep, or use a key)')); ?> <input type="password" name="password"></label>
			<label><?php p($l->t('Host key fingerprint')); ?>
				<input type="text" name="hostKey" placeholder="SHA256:…">
				<button type="button" data-action="host-key"><?php p($l->t('Detect')); ?></button>
			</label>
			<label data-level="advanced"><?php p($l->t('Verification')); ?>
				<select name="verify">
					<option value="auto"><?php p($l->t('Automatic (hash on the NAS if the user has a shell, else read back)')); ?></option>
					<option value="remote-hash"><?php p($l->t('Require hashing on the NAS')); ?></option>
					<option value="read-back"><?php p($l->t('Always read back')); ?></option>
				</select>
			</label>
			<p class="settings-hint" data-level="advanced"><?php p($l->t('A user with shell access lets nctier verify uploads with sha256sum on the NAS instead of downloading them again.')); ?></p>
			<button type="button" data-action="key-pair"><?php p($l->t('Generate key pair')); ?></button>
			<textarea id="nctier-public-key" readonly rows="3" hidden aria-label="<?php p($l->t('Public key for the NAS')); ?>"></textarea>
		</fieldset>

		<fieldset data-type="s3" hidden>
			<label><?php p($l->t('Endpoint')); ?> <input type="url" name="endpoint" placeholder="https://nas.example:9000"></label>
			<label data-level="advanced"><?php p($l->t('Region')); ?> <input type="text" name="region" placeholder="us-east-1"></label>
			<label><?php p($l->t('Bucket')); ?> <input type="text" name="bucket"></label>
			<label data-level="advanced"><?php p($l->t('Prefix (optional)')); ?> <input type="text" name="prefix"></label>
			<label><?php p($l->t('Access key')); ?> <input type="text" name="accessKey"></label>
			<label><?php p($l->t('Secret key (leave empty to keep)')); ?> <input type="password" name="secretKey"></label>
			<label data-level="advanced"><input type="checkbox" name="pathStyle" checked> <?php p($l->t('Path-style addressing')); ?></label>
			<label data-level="advanced"><input type="checkbox" name="verifyTls" checked> <?php p($l->t('Verify TLS certificate')); ?></label>
		</fieldset>

		<fieldset data-type="local" hidden>
			<label><?php p($l->t('Directory on this server')); ?> <input type="text" name="path" placeholder="/mnt/nas/nctier"></label>
		</fieldset>

		<div class="nctier-buttons">
			<button type="submit" class="primary"><?php p($l->t('Save')); ?></button>
			<button type="button" data-action="test"><?php p($l->t('Test connection')); ?></button>
			<button type="button" data-action="init"><?php p($l->t('Initialize store')); ?></button>
		</div>
		<pre id="nctier-store-result" class="nctier-result" hidden></pre>
	</form>

	<h3><?php p($l->t('2. What to move')); ?></h3>
	<form id="nctier-policy-form" class="nctier-form">
		<label><?php p($l->t('Mode')); ?>
			<select name="mode">
				<option value="off"><?php p($l->t('Off')); ?></option>
				<option value="dry-run"><?php p($l->t('Dry run (only report)')); ?></option>
				<option value="active"><?php p($l->t('Active')); ?></option>
			</select>
		</label>

		<fieldset class="nctier-types">
			<legend><?php p($l->t('Kinds of files to move')); ?></legend>
			<label><input type="checkbox" data-category="images"> <?php p($l->t('Pictures (also raw photos)')); ?></label>
			<label><input type="checkbox" data-category="videos"> <?php p($l->t('Videos')); ?></label>
			<label><input type="checkbox" data-category="archives"> <?php p($l->t('Archives (zip, 7z, rar, tar, gz, …)')); ?></label>
			<label><input type="checkbox" data-category="disk-images"> <?php p($l->t('Disk images (iso, img, vmdk, qcow2, …)')); ?></label>
			<label><input type="checkbox" data-category="audio"> <?php p($l->t('Audio')); ?></label>
			<label><input type="checkbox" data-category="documents"> <?php p($l->t('Documents (PDF and office files)')); ?></label>
			<label><input type="checkbox" data-category="software"> <?php p($l->t('Software (installers and packages)')); ?></label>
		</fieldset>
		<label data-level="advanced"><?php p($l->t('File types (MIME types, groups like image/* or endings like *.iso)')); ?> <input type="text" name="mimetypes"></label>

		<label><?php p($l->t('Move files not opened for (days)')); ?> <input type="number" name="min_age_days" min="1" placeholder="60"></label>
		<label><input type="checkbox" name="allow_user_pins" checked> <?php p($l->t('Users may keep files and folders local ("Never move to cold storage" in the Files app)')); ?></label>

		<label data-level="advanced"><?php p($l->t('Minimum size (KiB)')); ?> <input type="number" name="min_size_kib" min="64" placeholder="1024"></label>
		<label data-level="advanced"><?php p($l->t('Excluded folders (comma separated, relative to each user)')); ?> <input type="text" name="exclude_paths" placeholder="Documents, Work/*"></label>
		<p class="settings-hint" data-level="advanced"><?php p($l->t('A folder includes everything in it. * and ? also match across folders: *.tmp excludes such files in every folder.')); ?></p>
		<label data-level="advanced"><?php p($l->t('Only these groups (empty = everybody)')); ?> <input type="text" name="include_groups"></label>
		<label data-level="advanced"><?php p($l->t('Excluded groups')); ?> <input type="text" name="exclude_groups"></label>
		<label data-level="advanced"><?php p($l->t('Excluded users')); ?> <input type="text" name="exclude_users"></label>
		<label data-level="advanced"><input type="checkbox" name="previews_before_tiering" checked> <?php p($l->t('Create previews before moving (photo libraries stay browsable while the NAS is offline)')); ?></label>
		<label data-level="advanced"><input type="checkbox" name="use_fs_atime"> <?php p($l->t('Also count file system access times as use')); ?></label>
		<label data-level="advanced"><?php p($l->t('Time window from')); ?> <input type="time" name="window_start"> <?php p($l->t('to')); ?> <input type="time" name="window_end"></label>
		<label data-level="advanced"><?php p($l->t('Upload limit (KiB/s, 0 = unlimited)')); ?> <input type="number" name="upload_kibps" min="0" placeholder="0"></label>
		<label data-level="advanced"><?php p($l->t('Download limit (KiB/s, 0 = unlimited)')); ?> <input type="number" name="download_kibps" min="0" placeholder="0"></label>
		<label data-level="advanced"><?php p($l->t('At most this much per run (MiB)')); ?> <input type="number" name="max_mib_per_run" min="1" placeholder="51200"></label>
		<label data-level="advanced"><?php p($l->t('Wait after an upload before replacing the local copy (seconds)')); ?> <input type="number" name="settle_seconds" min="0" placeholder="900"></label>

		<h4 data-level="advanced"><?php p($l->t('Local copies')); ?></h4>
		<label data-level="advanced"><input type="checkbox" name="recall_on_access" checked> <?php p($l->t('Keep a local copy of files that are opened')); ?></label>
		<label data-level="advanced"><?php p($l->t('Local copy budget (MiB)')); ?> <input type="number" name="cache_budget_mib" min="0" placeholder="20480"></label>
		<label data-level="advanced"><?php p($l->t('Keep local copies for (days without access)')); ?> <input type="number" name="cache_ttl_days" min="1" placeholder="30"></label>
		<label data-level="advanced"><?php p($l->t('Minimum free local space (MiB)')); ?> <input type="number" name="min_free_mib" min="0" placeholder="10240"></label>

		<h4 data-level="advanced"><?php p($l->t('Deleting from the NAS')); ?></h4>
		<label data-level="advanced"><?php p($l->t('Keep unused data for (days)')); ?> <input type="number" name="gc_retention_days" min="0" placeholder="30"></label>
		<label data-level="advanced"><?php p($l->t('Then keep it in the NAS trash for (days)')); ?> <input type="number" name="remote_trash_days" min="0" placeholder="30"></label>
		<label data-level="advanced"><input type="checkbox" name="never_delete"> <?php p($l->t('Never delete anything from the NAS')); ?></label>
		<label data-level="advanced"><input type="checkbox" name="read_only_store"> <?php p($l->t('Read-only (for a cloned test instance)')); ?></label>

		<div class="nctier-buttons">
			<button type="submit" class="primary"><?php p($l->t('Save')); ?></button>
			<button type="button" data-action="dry-run"><?php p($l->t('Show what would be moved')); ?></button>
		</div>
		<pre id="nctier-policy-result" class="nctier-result" hidden></pre>
	</form>

	<h3><?php p($l->t('Environment')); ?></h3>
	<ul id="nctier-selftest" class="nctier-checks"></ul>
</div>
