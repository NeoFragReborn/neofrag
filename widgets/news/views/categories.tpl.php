<ul class="list-group list-group-flush">
	<?php foreach ($categories as $category): ?>
	<li class="list-group-item">
		<span class="badge text-bg-secondary float-end"><?php echo $category['nb_news'] ?></span>
		<a href="<?php echo url('news/category/'.$category['category_id'].'/'.$category['name']) ?>"><?php echo nf_texte($category['title']) /* échappé (audit du 2026-11-02) */ ?></a>
	</li>
	<?php endforeach ?>
</ul>
