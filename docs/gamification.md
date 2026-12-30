# Gamification, boutique & monétisation — NeoFrag Reborn

Pile **engagement → monnaie → boutique → VIP → argent réel**, construite le 2026-06-03. Toute la boucle
fonctionne **en points internes** ; l'argent réel (Stripe) est branché mais reste à activer (clés + revue
sécu). Vérifié par les [tests d'intégration](#tests-dintégration).

## Vue d'ensemble

```
   ACTIVITÉ                 STATUT (non dépensable)        MONNAIE (dépensable)
   commenter, poster,  ┌──► KARMA / réputation             POINTS  ───┐
   réagir, publier,    │    (paliers, badges, droits)      (solde)     │
   se connecter ───────┤                                               ▼
                       └──► POINTS (gain, anti-farm) ───────────►  BOUTIQUE
                                                                  (dépense points)
                                                       ┌────────────┼────────────┐
                                                    cosmétiques  grades/badges   VIP
                                                                              (durée + perks)
   Stripe (argent réel) ──recharge points / packs VIP──► crédit via gamification
   VIP / perk no_ads ──masque──► Régie pub
```

**Karma ≠ points** : le karma est une **réputation non dépensable** (prestige, paliers, déblocage de
droits) ; les points sont une **monnaie** gagnée puis dépensée. Les deux dérivent de l'activité.

**Packaging** : 2 modules couplés-mais-distincts — `gamification` (karma + points + VIP) et `shop`
(catalogue découplé, *merch-ready*) — plus `ads` (régie pub) et `payments` (rail Stripe).

## Module `gamification`

`modules/gamification/` — socle karma + points + VIP. API publique appelable via
`$this->module('gamification')->…`.

### Karma (réputation)
- Table `nf_karma` (cache par membre : `score`, `reactions_received`, `content_count`, `updated_at`).
- Score **dérivé** et recalculé : *réactions reçues × N + contenu publié × N + ancienneté × N/mois* (plafonnée).
- Recalcul **lazy** (si périmé > 24 h) et **immédiat** au toggle d'une réaction.
- Paliers : Novice → Bronze → Argent → Or → Platine → Diamant (badge coloré sur le profil).
- API : `get($uid)`, `recompute($uid)`, `tier($score)`, `badge($uid)`, `content_owner($type,$id)`, `on_reaction()`.

### Points (monnaie)
- Tables `nf_user_points` (solde `total`/`earned`/`spent`) + `nf_points_log` (transactions, audit + plafonds).
- API : `get_points($uid)`, `add_points($uid,$amount,$type,$reason)`, `earn($uid,$action)` (plafonné/jour),
  `spend_points($uid,$amount,$reason)` (refus si solde insuffisant), `daily_presence()`.
- Écritures **atomiques** : `spend_points` vérifie et débite le solde par la même requête
  (`… WHERE total >= montant`), `add_points` et `grant_vip` écrivent par un `INSERT … ON DUPLICATE KEY
  UPDATE` — lus puis réécrits, deux échanges simultanés n’en gardaient qu’un (2026-10-04).
- **Anti-farm** : plafond quotidien par action (somme des gains positifs du jour).
- **Hooks de gain** (pattern « appel direct » car les listeners cross-module sont lazy) :
  - commentaire posté → `modules/comments/comments.php`
  - réaction donnée / reçue → `modules/reactions/controllers/ajax.php`
  - sujet / message forum → listeners dans `modules/forum/forum.php::__init` (forum chargé pendant l'action)
  - news/article publié → `modules/news/controllers/admin.php`
  - présence quotidienne → `daily_presence()` (lazy, plafonné 1/jour)

### VIP (statut premium à durée)
- Table `nf_vip` (`expires_at`, `source`) — expiration vérifiée **en lazy** (pas de cron).
- API : `grant_vip($uid,$days,$source)` (cumule si déjà VIP), `is_vip($uid)`, `vip_expires($uid)`,
  `vip_days_left($uid)`, `vip_badge($uid)`.
- Octroyé par la boutique (item type `vip`) ou Stripe. Perks branchables sur `is_vip()` (zone forum, sans-pub…).

### Barème configurable
Admin → **Gamification**. Tous les gains/plafonds/poids sont en config (`nf_settings`), lus avec valeurs par
défaut (`cfg()`). Clés : `gam_karma_{reaction,content,seniority}`, `gam_pt_{action}`, `gam_cap_{action}`.

| Action | Points (défaut) | Plafond/jour |
|---|---|---|
| Commentaire | 5 | 50 |
| Message forum | 3 | 60 |
| Sujet forum | 10 | 30 |
| Réaction reçue | 2 | illimité |
| Réaction donnée | 1 | 20 |
| News/article publié | 20 | illimité |
| Connexion quotidienne | 5 | 5 (= 1×/jour) |

## Module `shop`

`modules/shop/` — boutique découplée (peut vendre des biens virtuels **et** du merch ; paiement
**enfichable** : points maintenant, argent réel plus tard).
- Tables `nf_shop_items` (catalogue : titre, **prix en points**, `type`, `payload`, stock, `unique_per_user`,
  actif, position) + `nf_shop_purchases` (inventaire).
- Page publique `/shop` (grille thémée, états possédé / points insuffisants / connexion). Achat AJAX
  `/ajax/shop/buy/{id}?_=<jeton>` : jeton de session des actions (`csrf_token()`) exigé, puis UNE transaction —
  débit atomique (`spend_points`, qui verrouille la ligne du membre), possession relue après, stock
  décrémenté par la base (`stock = stock - 1 … WHERE stock > 0`), enregistrement, effet.
- **Types d'items** : `group` (grade → assigne `nf_users_groups`, badge profil) · `vip` (→ `grant_vip`) ·
  `cosmetic` / `perk` / `merch` (possession enregistrée, consommée ailleurs : régie pub, profil, fulfilment).
- API : `items()`, `item($id)`, `owns($uid,$id)`, `owned_ids($uid)`, `has_perk($uid,$key)` (ex. `no_ads`).
- Admin : CRUD du catalogue.

## Module `ads` (régie publicitaire)

`modules/ads/` + widget `widgets/ads/` (plaçable dans toute zone via le Live Editor).
- Table `nf_ads` (bannière image ou bloc HTML/AdSense, `placement`, dates de diffusion, position,
  compteurs vues/clics).
- `render($placement)` : choisit une annonce active dans sa fenêtre de dates → **masquée si** le membre a
  le perk boutique `no_ads` **ou** est VIP (`is_vip`). Tracking de clic via `/ads/click/{id}`.
- Admin : CRUD des annonces. Rend effectifs le « Pass Sans-Pub » et le VIP.

## Zone forum VIP

Colonne `nf_forum_categories.vip_only` + case « Réservé aux membres VIP » à la création/édition d'une
catégorie (admin forum). Gate `_vip_locked()` dans `modules/forum/models/forum.php` : appliqué aux 3
chokepoints de lecture (`check_forum`/`check_topic`/`check_message` → inaccessible) et au filtrage des
listings (`get_categories`/`get_forums_tree` → masquée). Les **administrateurs voient tout**.

## Module `payments` (Stripe — argent réel)

`modules/payments/` — rail monétaire pour la **recharge de points** et les **packs VIP**.
- Tables `nf_payment_packs` (catalogue : `points` ou `vip`, prix, devise) + `nf_payments`
  (journal + **idempotence** via `event_id` unique ; `status` : `completed`, `to_review`, `refunded`, `disputed`).
- **Le paiement et son crédit se valident ensemble** (`fulfill()`, une transaction qui retient d'abord la ligne du
  membre) : deux notifications simultanées créditent une fois, et un crédit que la base refuse rend 503 — Stripe
  représente l'événement.
- Flux : `/payments` → **Stripe Checkout Session** (API cURL, métadonnées `user_id`/`kind`/`units`/`site`) →
  redirection paiement → **webhook** `checkout.session.completed` (crédit si `payment_status = paid`) ou, pour un
  moyen à encaissement différé (SEPA, virement), `checkout.session.async_payment_succeeded` une fois l'argent reçu.
- **Un compte Stripe pour plusieurs sites** : `site` dit d'où vient le paiement ; celui d'un autre site, ou d'un lien de
  paiement sans rapport, est clos sans rien créditer.
- **À vérifier** : un paiement sans membre correspondant, un remboursement complet (`charge.refunded`) ou une
  contestation (`charge.dispute.created`) se montre dans Admin → Paiements. Rien n'est repris tout seul. Contestation
  gagnée (`charge.dispute.closed`) : le paiement redevient normal ; ses jours, s'ils avaient été retirés, se rendent
  par la même carte (`retablir()`).
- **Retirer les jours** (`reprendre_adhesion()`) : chaque paiement d'adhésion note la période qu'il couvre (`covers_from`,
  `covers_until`) ; on n'en reprend que la part à venir, une seule fois (`withdrawn_at`), et les périodes payées ensuite
  avancent d'autant. Un remboursement arrivé avant le crédit laisse une marque : le paiement représenté ne crédite plus.
- **Le site a changé d'adresse** entre l'achat et l'argent (un prélèvement met plusieurs jours) : le paiement est mis de
  côté avec son membre (`pay_site_reperes`), à confirmer à la main — une copie du site aurait la même liste.
- **Webhook sécurisé** (`/payments/webhook`, sans langue, ouvert pendant la maintenance) : vérification **signature HMAC-SHA256 horodatée**
  (anti-rejeu, tolérance 5 min, `hash_equals`) + **idempotence** (clé unique `event_id`) avant de créditer
  via `gamification->add_points` / `grant_vip`.
- **Inerte sans ses deux secrets** (clé secrète et secret du webhook) : `is_configured()` (⚠ ne PAS nommer `is_enabled()` — réservé au routage des addons,
  cf. `output.php`). Boutons « Indisponible », webhook → 400.
- **Inerte sans Gamification** : le module la déclare dans `requires` (installée avec lui), et
  `vente_possible()` ferme la vente si elle manque ou est désactivée. Un paiement reçu dans ce cas n'est
  pas marqué traité : le webhook répond 503 et Stripe le représente plus tard (avant, il était
  enregistré « traité » sans rien créditer).
- Le bouton « Payer » appelle `/ajax/payments/checkout/{id}` : une adresse qui commence par `ajax/`,
  sans quoi c'est le contrôleur public qui répond — sans `_checkout`, donc 404.
- Admin : réglages Stripe (clés publique/secrète, secret de signature webhook) + CRUD packs.

### Activer Stripe (à faire, hors code)
1. Admin → **Paiements** → coller les clés Stripe (commencer en **mode test**) + activer.
2. Stripe Dashboard → créer un webhook sur `https://<site>/payments/webhook`, événements
   `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `charge.refunded`,
   `charge.dispute.created` et `charge.dispute.closed` → coller son **secret de signature**
   dans l'admin.
3. ⚠ **Revue sécu recommandée avant prod** (manipulation d'argent réel). Le parcours s’éprouve sans argent réel avec
   les clés de test de Stripe (`sk_test_…`) et ses cartes d’essai.

## Tests d'intégration

`tests/Integration/` — socle `IntegrationTestCase` (base de données réelle, **transaction rollback par
test** → isolation sans DDL ; connexion via `NF_TEST_DB_*`, skip propre si injoignable).

```bash
composer test:integration   # suite intégration (une base de test : NF_TEST_DB_*)
composer test               # tout
```

Sans base joignable, la suite complète échoue franchement plutôt que de se dire verte (voir
[development.md](development.md)).

Couvre la logique money-critique : math du solde de points, fenêtre du plafond quotidien, expiration VIP,
ownership boutique, perk `no_ads`, accès zone forum VIP, **idempotence du webhook**, et **cascades FK**
(suppression d'un membre → karma/points/log/vip/achats supprimés).

## Thèmes publics

Les thèmes distribués, chacun avec son identité et un mode jour/nuit, sont décrits dans
[components.md](components.md) ; en écrire un : le guide [Créer un thème](guide/create-a-theme.md). Réseaux sociaux
**globaux** (`nf_social_*`, partagés par tous les thèmes). Installation d'un addon déposé sur disque : admin → Addons → **« Scanner le disque »** (ou ZIP) ;
suppression d'un thème via l'action **« Supprimer »**.
