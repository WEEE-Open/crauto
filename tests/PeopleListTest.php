<?php

use PHPUnit\Framework\TestCase;

final class PeopleListTest extends TestCase
{
	public function testPeopleTablesSortBySurnameWithoutChangingDisplayNames(): void
	{
		$user = static function (string $uid, string $cn, $sn, bool $locked = false): array {
			return [
				'uid' => $uid,
				'cn' => $cn,
				'sn' => $sn,
				'nsaccountlock' => $locked ? 'true' : null,
				'createtimestamp' => '20260101000000Z',
				'safetytestdate' => null,
				'telegramnickname' => null,
				'telegramid' => null,
			];
		};
		$users = [
			$user('first', 'Ada Zani', 'Zani'),
			$user('lockedfirst', 'Bea Zani', 'Zani', true),
			$user('compound', 'Zoe "Z" De Luca', 'de Luca'),
			$user('lockedlast', 'Zac Bianchi', 'Bianchi', true),
			$user('same2', 'Yuri Rossi', 'Rossi'),
			$user('earlier', 'Xena Rossi', 'rossi'),
			$user('same1', 'Yuri Rossi', ['Rossi', 'Verdi']),
			$user('missing', 'No Surname', null),
		];

		// Render the real table template without loading the application layout or LDAP.
		$view = new class {
			public function render(array $users): void
			{
				require __DIR__ . '/../templates/userlist.php';
			}

			public function layout(string $name, array $data): void
			{
			}

			public function e(string $value): string
			{
				return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
			}
		};
		ob_start();
		try {
			$view->render($users);
		} finally {
			$html = ob_get_clean();
		}

		self::assertSame(2, preg_match_all('~<tbody>(.*?)</tbody>~s', $html, $tables));
		preg_match_all('~<a href="/people\.php\?uid=([^"]+)">~', $tables[1][0], $active);
		preg_match_all('~<a href="/people\.php\?uid=([^"]+)">~', $tables[1][1], $locked);
		self::assertSame(['missing', 'compound', 'earlier', 'same1', 'same2', 'first'], $active[1]);
		self::assertSame(['lockedlast', 'lockedfirst'], $locked[1]);
		self::assertStringContainsString('>Zoe &quot;Z&quot; De Luca</td>', $tables[1][0]);
		self::assertStringContainsString('>Zac Bianchi</td>', $tables[1][1]);
	}
}
