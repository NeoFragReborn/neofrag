<p class="float-end"><?php echo icon('fas fa-comments').' <a href="'.url('forum/'.$forum_id.'/'.url_title($title)).'">'.$title.'</a> '.icon('fas fa-user').' '.($user_id ? $this->user->link($user_id, $username) : '<i>'.$this->lang('Visiteur').'</i>').' '.icon('far fa-clock').' '.time_span($date) ?></p>
<big><b><a href="<?php echo url(\NF\Modules\Forum\Lib\Forum_Adresse::message((int) $topic_id, (string) $topic_title, (int) $message_id)) ?>"><?php echo nf_texte($topic_title) ?></a></b></big>
<br />
<br />
<p><?php echo $message ?></p>
