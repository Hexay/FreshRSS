<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DbRestoreTest extends TestCase {
	private string $dataPath = '';

	#[\Override]
	protected function setUp(): void {
		$this->dataPath = sys_get_temp_dir() . '/freshrss-db-restore-' . bin2hex(random_bytes(4));
		putenv('DATA_PATH=' . $this->dataPath);
		self::cli('prepare.php');
	}

	#[\Override]
	protected function tearDown(): void {
		putenv('DATA_PATH');
		recursive_unlink($this->dataPath);
	}

	private static function cli(string $command): string {
		return shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/cli/') . $command . ' 2>&1') ?: '';
	}

	public function testMissingBackupDoesNotAffectNextUsers(): void {
		self::cli('create-user.php --user alice --no-default-feeds');
		self::cli('create-user.php --user bob --no-default-feeds');
		self::cli('db-backup.php --quiet');
		unlink($this->dataPath . '/users/alice/backup.sqlite');
		self::assertFileExists($this->dataPath . '/users/bob/backup.sqlite');

		$output = self::cli('db-restore.php --delete-backup --force-overwrite');
		self::assertStringContainsString('backup not found for user “alice”', $output);
		self::assertStringNotContainsString('already exists for user “bob”', $output);
		self::assertStringContainsString('db-restore.php failed!', $output);
		self::assertFileDoesNotExist($this->dataPath . '/users/bob/backup.sqlite');
	}

	public function testUnreadableEntryFailsAndKeepsThePreviousBackup(): void {
		self::cli('create-user.php --user alice --no-default-feeds');
		self::assertStringNotContainsString('failed', self::cli('db-backup.php --quiet'));
		$backup = $this->dataPath . '/users/alice/backup.sqlite';
		$before = hash_file('sha256', $backup);

		// abs() of the smallest integer is an SQLite error, here while reading the second of three entries
		$pdo = new PDO('sqlite:' . $this->dataPath . '/users/alice/db.sqlite');
		$pdo->exec(<<<'SQL'
			INSERT INTO feed (id, url, category, name, website, description) VALUES (1, 'https://example.net/', 1, 'Feed', '', '');
			INSERT INTO entry (id, guid, title, author, content, link, date, hash, id_feed, tags)
				VALUES (1, 'a', '', '', '', '', 1, '', 1, ''), (2, 'b', '', '', '', '', 1, '', 1, ''), (3, 'c', '', '', '', '', 1, '', 1, '');
			ALTER TABLE entry RENAME TO entry_ok;
			CREATE VIEW entry AS SELECT id, guid, title, author, content, link, CASE WHEN id = 2 THEN abs(-9223372036854775807 - 1) ELSE date END AS date,
				lastSeen, lastModified, lastUserModified, hash, is_read, is_favorite, id_feed, tags, attributes FROM entry_ok;
			SQL);

		self::assertStringContainsString('db-backup.php failed!', self::cli('db-backup.php --quiet'));
		self::assertSame($before, hash_file('sha256', $backup));
		$rescued = (new PDO('sqlite:' . $backup . '.tmp'))->query('SELECT id FROM entry ORDER BY id');
		self::assertNotFalse($rescued);
		self::assertSame([1, 3], $rescued->fetchAll(PDO::FETCH_COLUMN));
	}
}
