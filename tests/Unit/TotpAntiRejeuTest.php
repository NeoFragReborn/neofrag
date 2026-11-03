<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use NF\NeoFrag\Libraries\Totp_Service;
use PHPUnit\Framework\TestCase;
use PragmaRX\Google2FA\Google2FA;

/**
 * Totp_Service::verify_step() : un code de double authentification ne sert qu'une fois (audit de sécurité du 2026-11-02).
 * Sans pas précédent, verifyKeyNewer() rendait TRUE au lieu du pas couvert : le pas retenu valait 1, et le même code se
 * rejouait.
 */
final class TotpAntiRejeuTest extends TestCase
{
	public function test_un_code_ne_sert_qu_une_fois(): void
	{
		$service = (new \ReflectionClass(Totp_Service::class))->newInstanceWithoutConstructor();
		$secret  = 'JBSWY3DPEHPK3PXP';
		$code    = (new Google2FA())->getCurrentOtp($secret);

		$pas = $service->verify_step($secret, $code, NULL);

		self::assertIsInt($pas, 'le premier code rend le pas qu’il couvre, pas TRUE');
		self::assertGreaterThan(1000000, $pas);
		self::assertFalse($service->verify_step($secret, $code, $pas), 'le même code, rejoué, est refusé');
		self::assertFalse($service->verify_step($secret, '000000', NULL), 'un faux code est refusé');
		self::assertFalse($service->verify_step($secret, 'abcdef', NULL), 'six chiffres seulement');
	}
}
