<?php foreach ($news as $news): ?>
<div class="d-flex align-items-start">
	<?php if ($news['image']): ?>
	<div class="me-3">
		<div class="img-cover" style="background-image: url(<?php echo NeoFrag()->model2('file', $news['image'])->path() ?>);"></div>
	</div>
	<?php endif ?>
	<div class="flex-grow-1">
		<a href="<?php echo url('news/category/'.$news['category_id'].'/'.$news['category_name']) ?>" class="badge text-bg-dark"><?php echo nf_texte($news['category_title']) /* échappé (audit du 2026-11-02) */ ?></a><br />
		<a href="<?php echo url('news/'.$news['news_id'].'/'.url_title($news['title'])) ?>"><?php echo nf_texte($news['title']) /* échappé (audit du 2026-11-02) */ ?></a><br />
	</div>
</div>
<?php endforeach ?>
