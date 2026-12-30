<?php if ($matches): ?>
<ul class="list-group list-group-flush">
	<?php foreach ($matches as $match): ?>
	<?php // Annoncé avant que sa rencontre ne soit saisie, un match n'a pas encore d'adversaire : son titre en tient lieu. ?>
	<?php $adversaire = $match['match']['opponent'] ?? NULL ?>
	<li class="list-group-item">
		<div class="row g-0 align-items-center">
			<?php if ($adversaire && $adversaire['image_id']): ?>
			<div class="text-center col-12 col-lg-1">
				<img src="<?php echo NeoFrag()->model2('file', $adversaire['image_id'])->path() ?>" class="img-fluid" alt="" />
			</div>
			<?php endif ?>
			<div class="col-<?php echo $adversaire && $adversaire['image_id'] ? 11 : 12 ?>">
				<span class="float-end"><small><?php echo icon('far fa-clock') ?> <?php echo nf_date($match['date']) ?></small></span>
				<a href="<?php echo url('events/'.$match['event_id'].'/'.url_title($match['title'])) ?>">
				<?php
					$opponent = $adversaire ? $adversaire['title'] : $match['title'];

					if ($adversaire && $adversaire['country'])
					{
						$opponent .= '<img src="'.url('images/flags/'.$adversaire['country'].'.png').'" data-bs-toggle="tooltip" title="'.country_name($adversaire['country']).'" style="margin-left: 10px;" alt="" />';
					}

					echo $opponent;
				?>
				</a>
			</div>
		</div>
	</li>
	<?php endforeach ?>
</ul>
<?php else: ?>
<div class="card-body"><?php echo $this->lang('Aucun match à venir...') ?></div>
<?php endif ?>
