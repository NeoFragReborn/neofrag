<style type="text/css">
.about-content {
	padding-top: <?php echo (int)$settings['padding_top'] ?>px;
	padding-right: <?php echo (int)$settings['padding_right'] ?>px;
	padding-bottom: <?php echo (int)$settings['padding_bottom'] ?>px;
	padding-left: <?php echo (int)$settings['padding_left'] ?>px;
	margin-top: <?php echo (int)$settings['margin_top'] ?>px;
	margin-right: <?php echo (int)$settings['margin_right'] ?>px;
	margin-bottom: <?php echo (int)$settings['margin_bottom'] ?>px;
	margin-left: <?php echo (int)$settings['margin_left'] ?>px;
}
</style>
<div class="about-content">
	<?php if ($settings['display_teamname'] == 'oui'): ?>
		<?php if ($this->config->nf_team_name): ?><h3 class="<?php echo $settings['teamname_align'] ?>"<?php echo $settings['style_title'] ? ' style="color: '.$settings['style_title'].'"' : '' ?>><?php echo nf_texte($this->config->nf_team_name) ?></h3><?php endif ?>
		<?php if ($settings['display_type'] == 'oui' || $settings['display_date'] == 'oui'): ?>
		<ul class="list-inline <?php echo $settings['teamname_align'] ? $settings['teamname_align'] : 'text-start' ?>"<?php echo $settings['style_title'] ? ' style="color: '.$settings['style_title'].'"' : '' ?>>
			<?php if ($settings['display_type'] == 'oui' && $this->config->nf_team_type): ?><li class="list-inline-item"><?php echo icon('fas fa-university').' '.$this->config->nf_team_type ?></li><?php endif ?>
			<?php if ($settings['display_date'] == 'oui' && $this->config->nf_team_creation): ?><li class="list-inline-item"><?php echo icon('fas fa-calendar-alt').' '.timetostr('j M Y', $this->config->nf_team_creation) ?></li><?php endif ?>
		</ul>
		<?php endif ?>
	<?php endif ?>
	<?php if ($settings['display_logo'] == 'oui' && $this->config->nf_team_logo): ?>
		<div class="<?php echo $settings['logo_align'] ?> mb-3">
			<img src="<?php echo NeoFrag()->model2('file', $this->config->nf_team_logo)->path() ?>" style="max-width: <?php echo (int)$settings['logo_width'] ?: 200 ?>px;" alt="" />
		</div>
	<?php endif ?>
	<?php if ($settings['display_biographie'] == 'oui' && $this->config->nf_team_biographie): ?>
		<div class="<?php echo $settings['biographie_align'] ?>"<?php echo $settings['style_text'] ? ' style="color: '.$settings['style_text'].'"' : '' ?>>
			<?php echo bbcode($this->config->nf_team_biographie) ?>
		</div>
	<?php endif ?>
</div>
