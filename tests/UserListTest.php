<?php

use PHPUnit\Framework\TestCase;
use WEEEOpen\Crauto\Template;

class UserListTest extends TestCase {
	private string $previousDir;

	protected function setUp(): void {
		// Template paths are relative to the public directory
		$this->previousDir = getcwd();
		chdir(__DIR__ . '/../public');
	}

	protected function tearDown(): void {
		chdir($this->previousDir);
	}

	private static function user(string $uid, string $cn, string $sn, ?string $locked = null): array {
		return [
			'uid' => $uid,
			'cn' => $cn,
			'sn' => $sn,
			'schacpersonaluniquecode' => null,
			'memberof' => [],
			'nsaccountlock' => $locked,
			'signedsir' => 'true',
			'safetytestdate' => null,
			'telegramid' => null,
			'telegramnickname' => null,
			'createtimestamp' => '20200101000000Z',
		];
	}

	public function testSortedBySurname() {
		$html = Template::create()->render('userlist', [
			'users' => [
				self::user('alice.zeta', 'Alice Zeta', 'Zeta'),
				self::user('bob.old', 'Bob Old', 'Old', 'true'),
				self::user('carl.beta', 'Carl Beta', 'beta'),
				self::user('dave.alpha', 'Dave Alpha', 'Alpha'),
				self::user('adam.beta', 'Adam Beta', 'Beta'),
				self::user('zoe.first', 'Zoe First', 'First', 'true'),
			],
			'error' => null,
		]);

		preg_match_all('#data-order="(\d+)">([^<]+)</td>#', $html, $matches);
		$this->assertSame(['Dave Alpha', 'Adam Beta', 'Carl Beta', 'Alice Zeta', 'Zoe First', 'Bob Old'], $matches[2]);
		$this->assertSame(['0', '1', '2', '5', '3', '4'], $matches[1]);
	}
}
