<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use NF\NeoFrag\Core\Url;

/** Ce qui reste ouvert pendant une maintenance : l'adresse entière est jugée, pas un morceau (2026-12-29). */
final class MaintenanceTest extends TestCase
{
	/** @return array<string, array{string, bool}> */
	public static function adresses(): array
	{
		return [
			'se connecter'                        => ['ajax/user/login', TRUE],
			'se connecter, avec la langue'        => ['fr/ajax/user/login', TRUE],
			'les comptes liés'                    => ['ajax/user/auth', TRUE],
			'par un service relié, et son retour' => ['fr/user/auth/discord', TRUE],
			'la page des comptes liés'            => ['user/auth', FALSE],
			'délier un compte'                    => ['user/auth/unlink/3', FALSE],
			'délier, sans numéro'                 => ['user/auth/unlink', FALSE],
			'mot de passe oublié'                 => ['ajax/user/lost-password', TRUE],
			'mot de passe oublié, le lien'        => ['user/lost-password/0a1b2c', TRUE],
			'mot de passe oublié, la fenêtre'     => ['en/ajax/user/lost-password/0a1b2c', TRUE],
			'se déconnecter'                      => ['user/logout', TRUE],
			'l\'accueil'                          => ['', FALSE],
			'le forum'                            => ['fr/forum', FALSE],
			'une adresse qui en contient une'     => ['forum/user/logout', FALSE],
			'une adresse qui commence par'        => ['ajax/user/login/x', FALSE],
			'un paiement Stripe confirmé'         => ['payments/webhook', TRUE],
			'avec la langue'                      => ['fr/payments/webhook', TRUE],
			'un don HelloAsso'                    => ['donations/webhook/helloasso', TRUE],
			'un service de dons inconnu'          => ['donations/webhook/autre', FALSE],
			'la page des paiements'               => ['fr/payments', FALSE],
			'une suite au webhook'                => ['payments/webhook/x', FALSE],
			'payer'                               => ['ajax/payments/checkout/1', FALSE],
			'l\'inscription'                      => ['ajax/user/register', FALSE],
		];
	}

	#[DataProvider('adresses')]
	public function test_ouverte_en_maintenance(string $adresse, bool $attendu): void
	{
		self::assertSame($attendu, Url::ouverte_en_maintenance($adresse));
	}
}
