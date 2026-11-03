<ul class="list-group list-group-flush">
	<?php foreach ($categories as $category): ?>
	<li class="list-group-item<?php echo ($this->url->request == 'gallery/'.$category['category_id'].'/'.$category['name']) ? ' active' : ''  ?>">
		<span class="badge text-bg-secondary float-end"><?php echo $category['nb_gallery'] ?></span>
		<a href="<?php echo url('gallery/'.$category['category_id'].'/'.$category['name']) ?>"><?php echo nf_texte($category['title']) /* échappé (audit du 2026-11-02) */ ?></a>
	</li>
	<?php endforeach ?>
</ul>
