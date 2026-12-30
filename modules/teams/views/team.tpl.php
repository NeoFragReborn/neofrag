<?php
/** @var int $matchs combien de matchs joués ; 0 : rien à montrer */
?>
<?php if ($image_id): ?>
<span class="badge text-bg-dark position-absolute mt-4 ms-4"><?php echo icon('fas fa-gamepad').' '.$game ?></span>
<img class="card-img" src="<?php echo NeoFrag()->model2('file', $image_id)->path() ?>" alt="">
<?php endif ?>
<div class="card-body">
	<div class="row align-items-center">
		<?php if ($icon_id): ?>
		<div class="col-12 col-lg-2 text-center">
			<img class="img-fluid rounded" src="<?php echo NeoFrag()->model2('file', $icon_id)->path() ?>" alt="">
		</div>
		<?php endif ?>
		<div class="col-<?php echo $icon_id ? '10' : '12' ?>">
			<h2 class="mb-0"><a href="<?php echo url('teams/'.$team_id.'/'.url_title($name)) ?>"><?php echo $title ?></a></h2>
			<ul class="list-inline mb-0">
				<li class="list-inline-item"><?php echo icon('fas fa-users').' '.$this->lang('%d joueur|%d joueurs', count($players), count($players)) ?></li>
				<?php if ($matchs): ?><li class="list-inline-item"><?php echo icon('fas fa-crosshairs').' '.$this->lang('%d match réalisé|%d matchs réalisés', $matchs, $matchs) ?></li><?php endif ?>
			</ul>
		</div>
	</div>
	<?php if ($description): ?>
	<hr />
	<h4><?php echo $this->lang('Présentation') ?></h4>
	<?php echo $description ?>
	<?php endif ?>
	<?php if ($players): ?>
	<h4 class="mt-4"><?php echo $this->lang('Nos joueurs') ?></h4>
	<ul class="list-inline mb-0">
		<?php foreach ($players as $player): $membre = $this->module('user')->model2('user', $player['user_id']); $presence = $membre->montre('statut') // un joueur qui cache sa présence n'a pas de pastille (chantier A, étape A2) ?>
		<li class="list-inline-item text-center" data-bs-toggle="tooltip" title="<?php echo nf_texte($player['username']).($presence ? ' — '.($player['online'] ? $this->lang('En ligne') : $this->lang('Hors ligne')) : '') ?>">
			<span style="position:relative;display:inline-block;">
				<?php echo $membre->avatar()->append_attr('class', 'm-auto') ?>
				<?php if ($presence): ?><span style="position:absolute;right:2px;bottom:2px;width:10px;height:10px;border-radius:50%;border:2px solid var(--nf-bg,#fff);background:<?php echo $player['online'] ? '#2ecc71' : '#9aa0a6' ?>;"></span><?php endif ?>
			</span>
			<small class="text-muted d-block"><?php echo $player['title'] ?></small>
		</li>
		<?php endforeach ?>
	</ul>
	<?php endif ?>
</div>
