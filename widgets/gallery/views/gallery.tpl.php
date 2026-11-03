<ul class="list-group list-group-flush">
	<?php foreach ($gallery as $gallery): ?>
	<li class="list-group-item<?php echo ($this->url->request == 'gallery/album/'.$gallery['gallery_id'].'/'.$gallery['name']) ? ' active' : ''  ?>">
		<span class="badge text-bg-secondary float-end"><?php echo $gallery['images'].' '.icon('far fa-image') ?></span>
		<a href="<?php echo url('gallery/album/'.$gallery['gallery_id'].'/'.$gallery['name']) ?>"><?php echo nf_texte($gallery['title']) /* échappé (audit du 2026-11-02) */ ?></a>
	</li>
	<?php endforeach ?>
</ul>
