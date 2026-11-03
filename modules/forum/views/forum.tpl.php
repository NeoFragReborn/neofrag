<table class="table table-hover" data-forum-view="topics">
	<thead class="forum-heading">
		<tr>
			<th colspan="2"><h5 class="m-0"><?php // Les titres passent par nf_texte() : ils comptaient sur le codage à l'enregistrement, fragile (audit du 2026-11-02). ?><?php echo icon($icon).' '.nf_texte($title) ?></h5></th>
			<th><h5 class="m-0"><?php echo icon('fas fa-signal') ?><span class="d-none d-sm-inline-block ms-1"><?php echo $this->lang('Statistiques') ?></span></h5></th>
			<th><h5 class="m-0"><?php echo icon('far fa-comment') ?><span class="d-none d-sm-inline-block ms-1"><?php echo $this->lang('Dernier message') ?></span></h5></th>
		</tr>
	</thead>
	<tbody class="forum-content">
		<?php foreach ($topics as $topic): ?>
		<tr>
			<td class="text-center">
				<?php echo $topic['icon'] ?>
			</td>
			<td>
				<?php
					if ($topic['count_messages'] > $this->config->forum_messages_per_page)
					{
						echo '<div class="float-end">'.$this->pagination->display('forum/topic/'.$topic['topic_id'].'/'.url_title($topic['title']), ceil($topic['count_messages'] / $this->config->forum_messages_per_page), 'xs').'</div>';
					}
				?>
				<h5 class="m-0"><?php echo \NF\Modules\Forum\Models\Forum::pastille_prefixe(($prefixes ?? [])[(int) $topic['prefix_id']] ?? NULL) ?> <a href="<?php echo url('forum/topic/'.$topic['topic_id'].'/'.url_title($topic['title'])) ?>"><?php echo nf_texte($topic['title']) ?></a><?php if (!empty($topic['solution_message_id'])): ?> <span class="forum-resolu" title="<?php echo $this->lang('Une réponse résout ce sujet') ?>"><?php echo icon('fas fa-check-circle').' '.$this->lang('Résolu') ?></span><?php endif ?></h5>
				<div><?php echo icon('fas fa-user').' '.($topic['user_id'] ? $this->user->link($topic['user_id'], $topic['username']) : $this->output->module()->auteur_sans_compte($topic['identity_name'] ?? NULL)).' '.icon('far fa-clock').' '.time_span($topic['date']) ?></div>
			</td>
			<td>
				<?php echo $this->lang('<b>%d</b> réponse|<b>%d</b> réponses', $topic['count_messages'], $topic['count_messages']) ?><br />
				<?php echo $this->lang('<b>%d</b> vue|<b>%d</b> vues', $topic['views'], $topic['views']) ?>
			</td>
			<td>
				<?php if ($topic['count_messages']): ?>
				<div><a href="<?php echo url('forum/topic/'.$topic['topic_id'].'/'.url_title($topic['title']).($topic['count_messages'] > $this->config->forum_messages_per_page ? '/page/'.ceil($topic['count_messages'] / $this->config->forum_messages_per_page) : '').'#'.$topic['last_message_id']) ?>"><?php echo icon('far fa-comment').' '.nf_texte(strip_tags(str_replace('<br />', ' ', bbcode($topic['message']))), 35) ?></a></div>
				<div><small><?php echo icon('fas fa-user').' '.($topic['last_user_id'] ? $this->user->link($topic['last_user_id'], $topic['last_username']) : $this->output->module()->auteur_sans_compte($topic['last_identity_name'] ?? NULL)).' '.icon('far fa-clock').' '.time_span($topic['last_message_date']) ?></small></div>
				<?php else: ?>
					<?php echo $this->lang('Pas de réponse') ?>
				<?php endif ?>
			</td>
		</tr>
		<?php endforeach ?>
		<?php if (empty($topics)): ?>
		<tr>
			<td colspan="4"><div class="alert alert-info text-center mb-0"><?php echo $this->lang('Aucun message') ?></div></td>
		</tr>
		<?php endif ?>
	</tbody>
</table>
