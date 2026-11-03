<style type="text/css">
#partners-carousel-<?php echo $id ?> .carousel-item > .row {
	padding: <?php echo ($total_partners > $display_number) ? '15px 40px' : '0 15px' ?>;
}

#partners-carousel-<?php echo $id ?> .partner-item {
	font-size: 16px;
	font-weight: bold;
	height: calc(<?php echo $display_height ?>px - 30px);
	line-height: calc(<?php echo $display_height ?>px - 30px);
	text-align: center;
}

#partners-carousel-<?php echo $id ?> .partner-item img.logo {
	height: auto;
	opacity: 0;
	vertical-align: middle;
}

#partners-carousel-<?php echo $id ?> .carousel-control-prev,
#partners-carousel-<?php echo $id ?> .carousel-control-next {
	width: 40px;
}
</style>
<div class="p-3">
	<div id="partners-carousel-<?php echo $id ?>" class="carousel slide" data-bs-ride="carousel">
		<div class="carousel-inner" role="listbox">
			<?php
			$i = 0;
			for ($slider = 1; $slider <= $total_slides; $slider++): ?>
			<div class="carousel-item<?php if ($slider == 1) echo ' active' ?>">
				<div class="row">
					<?php
					$max = $slider == $total_slides ? $total_partners - (($slider - 1) * $display_number) : $display_number;
					for ($partner = 1; $partner <= $max; $partner++)
					{
					?>
					<div class="col-<?php echo ceil(12 / $display_number) ?> partner-item">
						<a href="<?php echo url('partners/'.$partners[$i]['partner_id'].'/'.$partners[$i]['name']) ?>" target="_blank"<?php /* la page ouverte ne pilote pas celle-ci (audit du 2026-11-02) */ ?> rel="noopener">
							<?php if ($image_id = $partners[$i]['logo_'.$display_style]): ?>
							<img class="logo" src="<?php echo NeoFrag()->model2('file', $image_id)->path() ?>" alt="" />
							<?php else: ?>
							<?php echo nf_texte($partners[$i]['title']) /* échappé (audit du 2026-11-02) */ ?>
							<?php endif ?>
						</a>
					</div>
					<?php
						$i++;
					}
					?>
				</div>
			</div>
			<?php endfor ?>
		</div>
		<?php if ($total_slides > 1): ?>
		<button class="carousel-control-prev" type="button" data-bs-target="#partners-carousel-<?php echo $id ?>" data-bs-slide="prev">
			<span class="carousel-control-prev-icon" aria-hidden="true"></span>
			<span class="visually-hidden"><?php echo $this->lang('Précédent') ?></span>
		</button>
		<button class="carousel-control-next" type="button" data-bs-target="#partners-carousel-<?php echo $id ?>" data-bs-slide="next">
			<span class="carousel-control-next-icon" aria-hidden="true"></span>
			<span class="visually-hidden"><?php echo $this->lang('Suivant') ?></span>
		</button>
		<?php endif ?>
	</div>
</div>
