<?php foreach ($messages as $message): ?>
<div class="d-flex align-items-start">
	<div class="me-3">
		<?php echo $this->module('user')->model2('user', $message['user_id'])->avatar() ?>
	</div>
	<div class="flex-grow-1">
		<a href="<?php echo url('forum/topic/'.$message['topic_id'].'/'.url_title($message['topic_title'])) ?>#<?php echo $message['message_id'] ?>" data-bs-toggle="tooltip" title="<?php echo nf_texte($message['topic_title']) /* échappé (audit du 2026-11-02) */ ?>"><?php echo str_shortener(strip_tags(str_replace('<br />', ' ', bbcode($message['message']))), 150) ?></a><br />
		<small><?php echo icon('far fa-clock').' '.time_span($message['date']) ?></small>
	</div>
</div>
<?php endforeach ?>
