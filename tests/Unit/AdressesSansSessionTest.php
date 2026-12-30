<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use NF\NeoFrag\Core\Session;
use PHPUnit\Framework\TestCase;

/**
 * Les adresses qu'un programme appelle n'ouvrent pas de session (Session::adresse_sans_session()) : ni l'API, ni les
 * notifications de Stripe et des services de dons. Chacune laissait une ligne dans nf_session (audit du 2026-12-29).
 */
final class AdressesSansSessionTest extends TestCase
{
	public function test_l_api_et_les_notifications_n_ont_pas_de_session(): void
	{
		foreach (['api/v1/members', 'fr/api/v1', 'payments/webhook', 'en/payments/webhook', 'donations/webhook/helloasso', 'fr/donations/webhook/ko-fi'] as $adresse)
		{
			$this->assertTrue(Session::adresse_sans_session($adresse), $adresse);
		}
	}

	public function test_les_pages_des_visiteurs_en_gardent_une(): void
	{
		foreach (['', 'fr', 'payments', 'fr/donations', 'donations/webhooks', 'admin/api', 'news/3/api', 'ajax/payments/checkout/1', 'xyz/api/v1'] as $adresse)
		{
			$this->assertFalse(Session::adresse_sans_session($adresse), $adresse);
		}
	}
}
