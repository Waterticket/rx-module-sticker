<?php
/*! Copyright (C) 2016 BGM STORAGE. All rights reserved. */

/**
 * @class  stickerController
 * @author Huhani (mmia268@gmail.com)
 * @brief  Sticker module controller class.
 */

use Rhymix\Framework\Queue;
use Rhymix\Modules\Sticker\Services\ImageProcessor;

class stickerController extends sticker
{
	protected $pendingDocumentStickers = array();

	function init()
	{
		//직접적으로 sticker모듈이 로딩되었을 때만 적용됨.
		$oStickerModel = StickerModel::getInstance();

		$this->module_config = $oStickerModel->getConfig();
		$this->module_config->start_time = date('YmdHis');

		// 스티커 모듈의 정보와 권한을 기준으로 처리한다.
		$sticker_info = ModuleModel::getModuleInfoByMid('sticker');
		$this->module_srl = $sticker_info->module_srl ?? null;
		$this->grant = ModuleModel::getGrant($sticker_info, $this->user, $this->xml_info);
	}

	function triggerDeleteMember($obj)
	{
		$member_srl = $obj->member_srl;
		if (!$member_srl)
		{
			return $this->createObject();
		}
		executeQuery('sticker.deleteStickerBuyAllByMemberSrl', $obj);

		return $this->createObject();
	}

	function triggerBeforeModuleInit($obj)
	{
		if (!Context::get('is_logged'))
		{
			return $this->createObject();
		}

		$oStickerModel = StickerModel::getInstance();
		$module_config = $oStickerModel->getConfig();

		if ($module_config->add_member_menu === "Y")
		{
			Context::loadLang('./modules/sticker/lang/lang.xml');

			$oMemberController = MemberController::getInstance();
			$oMemberController->addMemberMenu('dispStickerMylist', 'cmd_sticker_mypage');
		}

		return $this->createObject();
	}

	function triggerMemberMenu($obj)
	{
		$member_srl = Context::get('target_srl');
		$mid = Context::get('cur_mid');

		if (!$member_srl || !$mid)
		{
			return $this->createObject();
		}

		$logged_info = Context::get('logged_info');

		$oModuleModel = ModuleModel::getInstance();
		$columnList = array('module');
		$cur_module_info = $oModuleModel->getModuleInfoByMid($mid, 0, $columnList);

		if ($cur_module_info->module != 'sticker')
		{
			return $this->createObject();
		}

		if ($logged_info && $member_srl === $logged_info->member_srl)
		{
			$member_info = $logged_info;
		}
		else
		{
			$member_info = MemberModel::getMemberInfoByMemberSrl($member_srl);
		}

		if (!$member_info->user_id)
		{
			return $this->createObject();
		}

		$url = getUrl('', 'mid', 'sticker', 'search_target', 'nick_name', 'search_keyword', $member_info->nick_name);
		$oMemberController = MemberController::getInstance();
		$oMemberController->addMemberPopupMenu($url, 'cmd_view_own_sticker', '');

		return $this->createObject();
	}

	function triggerBeforeInsertDocument($obj)
	{
		return $this->_processDocumentStickers($obj, false);
	}

	function triggerBeforeUpdateDocument($obj)
	{
		return $this->_processDocumentStickers($obj, true);
	}

	function triggerAfterInsertDocument($obj)
	{
		return $this->_accountDocumentStickers($obj);
	}

	function triggerAfterUpdateDocument($obj)
	{
		return $this->_accountDocumentStickers($obj);
	}

	function _processDocumentStickers($obj, $is_update)
	{
		$oStickerModel = StickerModel::getInstance();
		$module_config = $oStickerModel->getConfig();

		if ($module_config->use != "Y")
		{
			return $this->createObject();
		}

		$logged_info = Context::get('logged_info');
		$member_srl = $logged_info ? (int)$logged_info->member_srl : 0;
		$stickers = array();
		$content = preg_replace('/{@sticker:[0-9]+\|[0-9]+}/i', '', (string)$obj->content);
		$content = preg_replace_callback('/<img\b[^>]*\bdata-rx-sticker(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?[^>]*>/i', function($match) use (&$stickers, $member_srl, $logged_info){
			if(!preg_match('/\bdata-rx-sticker\s*=\s*(["\'])([0-9]+)\|([0-9]+)\1/i', $match[0], $identity)) return '';
			$sticker_srl = (int)$identity[2];
			$sticker_file_srl = (int)$identity[3];
			$is_admin = $logged_info && ($logged_info->is_admin ?? 'N') === 'Y';
			if((!$is_admin && !$this->_checkFakeSticker($sticker_srl, $sticker_file_srl, $member_srl)) || !$this->_checkUsableSticker($sticker_srl)) return '';
			$output = $this->_getStickerComment($sticker_file_srl);
			if(!$output->toBool() || empty($output->data) || (int)$output->data->sticker_srl !== $sticker_srl) return '';
			$stickers[] = array($sticker_srl, $sticker_file_srl);
			return $this->_documentStickerTag($output->data, $match[0]);
		}, $content);

		$limit = max(0, (int)($module_config->doc_max_sticker_count ?? 30));
		if($limit && count($stickers) > $limit) return $this->createObject(-1, 'msg_exceed_document_sticker_count');
		$obj->content = $content;
		$pending = $stickers;
		if($is_update && !empty($obj->document_srl)){
			$document = DocumentModel::getDocument($obj->document_srl);
			$old = $this->_extractDocumentStickerIds($document ? (string)$document->get('content') : '');
			foreach($old as $identity){
				$key = array_search($identity, $pending);
				if($key !== false) unset($pending[$key]);
			}
		}
		$this->pendingDocumentStickers[spl_object_id($obj)] = array_values($pending);
		return $this->createObject();
	}

	function _accountDocumentStickers($obj)
	{
		$key = spl_object_id($obj);
		$stickers = $this->pendingDocumentStickers[$key] ?? array();
		unset($this->pendingDocumentStickers[$key]);
		$logged_info = Context::get('logged_info');
		$member_srl = $logged_info ? (int)$logged_info->member_srl : 0;
		foreach($stickers as $identity){
			$this->_increaseStickerUsedCount($identity[0], $identity[1], $member_srl);
			$log = new stdClass();
			$log->sticker_srl = $identity[0];
			$log->sticker_file_srl = $identity[1];
			$log->member_srl = $member_srl;
			$log->document_srl = (int)($obj->document_srl ?? 0);
			$log->type = 'insertDocumentSticker';
			$this->insertStickerLog($log);
		}
		return $this->createObject();
	}

	function _extractDocumentStickerIds($content)
	{
		$stickers = array();
		preg_match_all('/\bdata-rx-sticker\s*=\s*(["\'])([0-9]+)\|([0-9]+)\1/i', $content, $matches, PREG_SET_ORDER);
		foreach($matches as $match) $stickers[] = array((int)$match[2], (int)$match[3]);
		return $stickers;
	}

	function _documentStickerTag($data, $source_tag)
	{
		$width = 100;
		$height = 100;
		if(preg_match('/\bwidth\s*=\s*(["\']?)([0-9]+)\1/i', $source_tag, $match)) $width = min(100, max(24, (int)$match[2]));
		if(preg_match('/\bheight\s*=\s*(["\']?)([0-9]+)\1/i', $source_tag, $match)) $height = min(100, max(24, (int)$match[2]));
		if(preg_match('/\bstyle\s*=\s*(["\'])(.*?)\1/i', $source_tag, $match)){
			if(preg_match('/(?:^|;)\s*width\s*:\s*([0-9]+)px/i', $match[2], $size)) $width = min(100, max(24, (int)$size[1]));
			if(preg_match('/(?:^|;)\s*height\s*:\s*([0-9]+)px/i', $match[2], $size)) $height = min(100, max(24, (int)$size[1]));
		}
		$is_video = str_ends_with(strtolower((string)$data->url), '.mp4');
		$src = $is_video ? substr($data->url, 0, -4) . '.webp' : $data->url;
		return sprintf(
			'<img src="%s" alt="%s" width="%d" height="%d" style="width:%dpx;height:%dpx" data-rx-sticker="%d|%d" data-rx-sticker-type="%s">',
			htmlspecialchars($src, ENT_QUOTES, 'UTF-8'), htmlspecialchars($data->title, ENT_QUOTES, 'UTF-8'),
			$width, $height, $width, $height, $data->sticker_srl, $data->sticker_file_srl, $is_video ? 'video' : 'image'
		);
	}

	function triggerBeforeInsertComment($obj)
	{
		$oStickerModel = StickerModel::getInstance();
		$module_config = $oStickerModel->getConfig();

		if ($module_config->use != "Y")
		{
			return $this->createObject();
		}

		$logged_info = Context::get('logged_info');

		$member_srl = $logged_info ? $logged_info->member_srl : 0;
		$content = html_entity_decode($obj->content);
		preg_match('/{@sticker:([0-9]+)\|([0-9]+)}/i', $content, $match);
		if (!empty($match))
		{
			$checkFake = $this->_checkFakeSticker($match[1], $match[2], $member_srl);
			if (!$checkFake)
			{
				return $this->createObject(-1, 'invalid sticker');
			}

			$isUsable = $this->_checkUsableSticker($match[1]);
			if (!$isUsable)
			{
				return $this->createObject(-1, 'disalbe sticker');
			}

			if ($module_config->cmt_max_sticker_count != 0)
			{
				$writeStickeCount = $oStickerModel->getCommentSticekrCountByDocumentSrl($obj->document_srl, $member_srl);
				if ($writeStickeCount >= intval($module_config->cmt_max_sticker_count))
				{
					return $this->createObject(-1, 'msg_exceed_wrote_sticker_count');
				}
			}


			$obj->content = "{@sticker:" . $match[1] . "|" . $match[2] . "}";

			$this->_increaseStickerUsedCount($match[1], $match[2], $member_srl);
		}
		else
		{
			$isHiddenSticker = $this->_checkStickerInContent($content);
			if ($isHiddenSticker)
			{
				return $this->createObject(-1, 'invalid sticker');
			}
		}

	}

	function triggerBeforeUpdateComment($obj)
	{
		$oStickerModel = StickerModel::getInstance();
		$module_config = $oStickerModel->getConfig();

		if ($module_config->use != "Y")
		{
			return $this->createObject();
		}

		$logged_info = Context::get('logged_info');

		if ($module_config->cmt_allow_modify === "N" && (!$logged_info || ($logged_info && $logged_info->is_admin !== 'Y')))
		{
			$oCommentModel = CommentModel::getInstance();
			$oComment = $oCommentModel->getComment($obj->comment_srl);

			if ($oComment && $oComment->isExists())
			{
				if (preg_match('/{@sticker:[0-9]+\|[0-9]+}/i', $oComment->content))
				{
					return $this->createObject(-1, 'msg_invalid_update_comment');
				}
			}
		}

		$member_srl = $logged_info ? $logged_info->member_srl : 0;
		$content = html_entity_decode($obj->content);
		preg_match('/{@sticker:([0-9]+)\|([0-9]+)}/i', $content, $match);
		if (!empty($match))
		{
			$checkFake = $this->_checkFakeSticker($match[1], $match[2], $member_srl);
			if (!$checkFake)
			{
				return $this->createObject(-1, 'invalid sticker');
			}

			$isUsable = $this->_checkUsableSticker($match[1]);
			if (!$isUsable)
			{
				return $this->createObject(-1, 'disalbe sticker');
			}

			if ($module_config->cmt_max_sticker_count != 0)
			{
				$writeStickeCount = $oStickerModel->getCommentSticekrCountByDocumentSrl($obj->document_srl, $member_srl);
				if ($writeStickeCount > intval($module_config->cmt_max_sticker_count))
				{
					return $this->createObject(-1, 'msg_exceed_wrote_sticker_count');
				}
			}

			$obj->content = "{@sticker:" . $match[1] . "|" . $match[2] . "}";
		}
		else
		{
			$isHiddenSticker = $this->_checkStickerInContent($content);
			if ($isHiddenSticker)
			{
				return $this->createObject(-1, 'invalid sticker');
			}
		}

	}


	function triggerBeforeDisplay(&$obj)
	{
		$temp_output = preg_replace_callback('/<!--BeforeComment\(([0-9]+),([0-9]+)\)-->.*{@sticker:([0-9]+)\|([0-9]+)}.*<!--AfterComment\([0-9]+,[0-9]+\)-->/', array(
			$this,
			'stickerCommentCallback'
		), $obj);
		$temp_output = preg_replace_callback('/<a\b[^>]*>\s*<img\b[^>]*\bdata-rx-sticker(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?[^>]*>\s*<\/a>|<img\b[^>]*\bdata-rx-sticker(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?[^>]*>/i', array(
			$this,
			'stickerDocumentCallback'
		), $temp_output);
		if ($temp_output)
		{
			$obj = $temp_output;
		}
		if (Context::getResponseMethod() === 'HTML')
		{
			$obj = Rhymix\Modules\Sticker\Controllers\EventHandlers::getInstance()->replaceNotifyMarkers((string)$obj);
		}
		return $this->createObject();
	}

	function stickerDocumentCallback($matches)
	{
		if(!preg_match('/\bdata-rx-sticker\s*=\s*(["\'])([0-9]+)\|([0-9]+)\1/i', $matches[0], $identity)) return $this->_getStickerDeleteMsg();
		$output = $this->_getStickerComment((int)$identity[3]);
		if(!$output->toBool() || empty($output->data) || (int)$output->data->sticker_srl !== (int)$identity[2] || ($output->data->status ?? 'STOP') === 'STOP') return $this->_getStickerDeleteMsg();
		$width = preg_match('/\bwidth\s*=\s*(["\']?)([0-9]+)\1/i', $matches[0], $size) ? min(100, max(24, (int)$size[2])) : 100;
		$height = preg_match('/\bheight\s*=\s*(["\']?)([0-9]+)\1/i', $matches[0], $size) ? min(100, max(24, (int)$size[2])) : 100;
		$is_video = str_ends_with(strtolower((string)$output->data->url), '.mp4');
		$title = htmlspecialchars((string)$output->data->title, ENT_QUOTES, 'UTF-8');
		$sticker_url = htmlspecialchars(getUrl(array(
			'mid' => 'sticker',
			'sticker_srl' => $output->data->sticker_srl,
		)), ENT_QUOTES, 'UTF-8');
		if($is_video){
			$media = sprintf(
				'<video src="%s" poster="%s" width="%d" height="%d" autoplay muted loop playsinline preload="metadata" style="width:100%%;height:100%%;display:block" data-rx-sticker="%d|%d" data-rx-sticker-type="video"></video>',
				htmlspecialchars($output->data->url, ENT_QUOTES, 'UTF-8'),
				htmlspecialchars(substr($output->data->url, 0, -4) . '.webp', ENT_QUOTES, 'UTF-8'),
				$width, $height, $output->data->sticker_srl, $output->data->sticker_file_srl
			);
		}else{
			$media = sprintf(
				'<img src="%s" alt="%s" width="%d" height="%d" style="width:100%%;height:100%%;display:block" data-rx-sticker="%d|%d" data-rx-sticker-type="image">',
				htmlspecialchars($output->data->url, ENT_QUOTES, 'UTF-8'), $title,
				$width, $height, $output->data->sticker_srl, $output->data->sticker_file_srl
			);
		}
		return sprintf(
			'<a href="%s" title="%s" style="display:inline-block;width:%dpx;height:%dpx;vertical-align:middle;line-height:0">%s</a>',
			$sticker_url, $title, $width, $height, $media
		);
	}

	function stickerCommentCallback($matches)
	{
		$output = $this->_getStickerComment($matches[4]);
		$part = "";
		if (!empty($output->data))
		{
			$data = $output->data;
			$file_name = (string)$data->file_name;
			$file_name = ($pos = strrpos($file_name, ".")) === false ? $file_name : substr($file_name, 0, $pos);

			$sticker_url = getUrl([
				'mid' => 'sticker',
				'sticker_srl' => $data->sticker_srl,
			]);

			//!!!S
			if (empty($_COOKIE['txtmode']))
			{
				// 텍스트 치환
				if (str_ends_with($data->url, '.mp4'))
				{
					$poster = substr($data->url, 0, -4) . '.webp';
					$part = '<!--BeforeComment(' . $matches[1] . ',' . $matches[2] . ')--><div class="comment_' . $matches[1] . '_' . $matches[2] . ' xe_content"><a href="' . $sticker_url . '" title="' . $data->title . '" style="display:block;width:140px !important;height:140px !important;border-radius:3px;overflow:hidden;"><video src="' . $data->url . '" poster="' . $poster . '" autoplay muted loop playsinline preload="metadata" loading="lazy" style="width:100%;height:100%;object-fit:cover;display:block;"></video></a></div><!--AfterComment(' . $matches[1] . ',' . $matches[2] . ')-->';
				}
				else
				{
					$part = '<!--BeforeComment(' . $matches[1] . ',' . $matches[2] . ')--><div class="comment_' . $matches[1] . '_' . $matches[2] . ' xe_content"><a href="' . $sticker_url . '" title="' . $data->title . '" style="display:block;background-image:url(' . $data->url . ');background-size:cover;background-position:50% 50%;width:140px !important;height:140px !important;border-radius:3px;" alt="' . $file_name . '"></a></div><!--AfterComment(' . $matches[1] . ',' . $matches[2] . ')-->';
				}
			}
			else
			{
				$part = '<!--BeforeComment(' . $matches[1] . ',' . $matches[2] . ')--><div class="txtmode comment_' . $matches[1] . '_' . $matches[2] . ' xe_content"><p style="margin:1em;">데이터 절약 모드 작동중<BR><a href="' . $sticker_url . '" target="_blank" style="color:#777;">(' . $data->title . ')</a></p></div><!--AfterComment(' . $matches[1] . ',' . $matches[2] . ')-->';
			}
			//!!!E
		}
		else
		{
			$delete_msg = $this->_getStickerDeleteMsg();
			$part = '<!--BeforeComment(' . $matches[1] . ',' . $matches[2] . ')--><div class="comment_' . $matches[1] . '_' . $matches[2] . ' xe_content">' . $delete_msg . '</div><!--AfterComment(' . $matches[1] . ',' . $matches[2] . ')-->';
		}
		return $part;
	}

	function procStickerCommentInsert()
	{

	}

	function procStickerBuy()
	{
		$sticker_srl = Context::get('sticker_srl');
		$logged_info = Context::get('logged_info');

		if (!$logged_info || !$sticker_srl)
		{
			return $this->createObject(-1, 'msg_invalid_access');
		}

		$member_srl = $logged_info->member_srl;

		if (!$this->grant->buy)
		{
			return $this->createObject(-1, 'msg_access_denied');
		}

		$sticker_srl = (int)$sticker_srl;
		$point_changed_members = array();
		$is_completed = false;

		// 구매 확인부터 기록까지 한 트랜잭션으로 처리한다.
		// 잠금은 다른 조회보다 먼저 해야 이후 조회에서 최신 값을 읽을 수 있다.
		$oDB = DB::getInstance();
		$oDB->begin();
		try
		{
			$oDB->query('SELECT sticker_srl FROM sticker WHERE sticker_srl = ? FOR UPDATE', $sticker_srl)->fetchAll();
			$oDB->query('SELECT member_srl FROM member WHERE member_srl = ? FOR UPDATE', $member_srl)->fetchAll();
			$oDB->query('SELECT member_srl FROM point WHERE member_srl = ? FOR UPDATE', $member_srl)->fetchAll();

			$oStickerModel = StickerModel::getInstance();
			$sticker = $oStickerModel->getSticker($sticker_srl);
			if (!$sticker)
			{
				return $this->createObject(-1, 'msg_invalid_sticker');
			}

			$start_date = (int)$sticker->start_date;
			$end_date = (int)$sticker->end_date;
			$date = (int)$this->module_config->start_time;
			$bought_count = $sticker->bought_count;
			$buy_limit = $sticker->buy_limit;
			$status = $sticker->status;
			if ($buy_limit > 0 && $bought_count >= $buy_limit)
			{
				return $this->createObject(-1, 'msg_sold_out_sticker');
			}
			if (($start_date && $date < $start_date) || ($end_date && $date > $end_date))
			{
				return $this->createObject(-1, 'msg_not_sale_date');
			}
			if ($status !== "PUBLIC")
			{
				return $this->createObject(-1, 'msg_not_sale_sticker');
			}

			$checkBuySticker = $oStickerModel->checkBuySticker($member_srl, $sticker_srl);
			if ($checkBuySticker)
			{
				return $this->createObject(-1, 'msg_already_bought_sticker');
			}

			$isDefaultSticker = $this->_checkDefaultSticker($sticker_srl);
			if ($isDefaultSticker)
			{
				return $this->createObject(-1, 'msg_default_sticker');
			}

			$buyCount = $this->_getStickerBuyCount($member_srl);
			if ($this->module_config->buy_limit != 0 && $buyCount >= $this->module_config->buy_limit)
			{
				return $this->createObject(-1, 'msg_exceed_bougth_count');
			}

			if (!$this->grant->free)
			{
				$oPointModel = PointModel::getInstance();
				$point = intval($oPointModel->getPoint($member_srl, true));

				if ($sticker->price > $point)
				{
					return $this->createObject(-1, 'msg_not_enough_point');
				}

				$point_changed_members = array($sticker->member_srl, $member_srl);
				if (!$this->_setBuyMemberPoint($sticker->member_srl, $member_srl, $sticker->price))
				{
					return $this->createObject(-1, 'msg_fail_buy_sticker');
				}
			}

			$date = $this->module_config->start_time;
			$sequence = getNextSequence();
			$expdate = $sticker->exptime ? date("YmdHis", mktime(date('H') + $sticker->exptime, date('i'), date('s'), date('m'), date('d'), date('Y'))) : null;

			$args = new stdClass();
			$args->idx = $sequence;
			$args->member_srl = $member_srl;
			$args->sticker_srl = $sticker_srl;
			$args->use_point = $sticker->price;
			$args->expdate = $expdate;
			$args->ipaddress = $_SERVER['REMOTE_ADDR'];
			$args->list_order = $sequence * -1;
			$args->regdate = $date;
			$output = executeQuery('sticker.insertBuyStickerInfo', $args);
			if (!$output->toBool())
			{
				return $this->createObject(-1, 'msg_fail_buy_sticker');
			}

			$checkBuyHistoryToday = $this->_checkBuyStickerToday($member_srl, $sticker_srl);
			if ($sticker->member_srl != $member_srl && $checkBuyHistoryToday === 0)
			{
				$this->_increaseStickerBuyCount($sticker_srl);
			}

			$args->type = "buySticker";
			$this->insertStickerLog($args);

			$oDB->commit();
			$is_completed = true;
		}
		finally
		{
			if (!$is_completed)
			{
				// 교착 상태가 발생하면 DB가 트랜잭션을 이미 취소했을 수 있다.
				if ($oDB->getHandle()->inTransaction())
				{
					$oDB->rollback();
				}

				// setPoint()가 갱신한 포인트 캐시를 취소된 DB 값으로 되돌린다.
				foreach ($point_changed_members as $target_srl)
				{
					PointModel::getPoint($target_srl, true);
					MemberController::clearMemberCache($target_srl);
				}
			}
		}

		$this->setMessage('success_buy_sticker');

	}

	function procStickerBuyOrderChange()
	{
		$sticker_srl = Context::get('sticker_srl');
		$logged_info = Context::get('logged_info');
		$move = Context::get('move');

		if (!$logged_info || !$sticker_srl || !$move || !in_array($move, array('up', 'down')))
		{
			return $this->createObject(-1, 'msg_invalid_access');
		}

		$member_srl = $logged_info->member_srl;
		$date = $this->module_config->start_time;

		$args = new stdClass();
		$args->member_srl = $member_srl;
		$args->sticker_srl = $sticker_srl;
		$args->date = $date;
		$output = executeQuery('sticker.getStickerBuy', $args);
		if (!$output->toBool() || empty($output->data))
		{
			return $this->createObject(-1, 'msg_invalid_sticker');
		}
		if (is_array($output->data))
		{
			return $this->createObject(-1, 'msg_multiple_useable_same_sticker');
		}
		$list_order = $output->data->list_order;

		$args1 = new stdClass();
		$args1->member_srl = $member_srl;
		if ($move === 'up')
		{
			$args1->order_up = $list_order;
			$args1->order_type = 'desc';
		}
		else
		{
			$args1->order_down = $list_order;
			$args1->order_type = 'asc';
		}

		$args1->list_count = 1;
		$args1->page = 1;
		$args1->date = $date;
		$output = executeQuery('sticker.getStickerOrder', $args1);
		if (!$output->toBool() || empty($output->data))
		{
			return $this->createObject(-1, 'msg_invalid_access');
		}
		$getStickerObj = current($output->data);
		$swap_sticker_srl = $getStickerObj->sticker_srl;
		$swap_list_order = $getStickerObj->list_order;

		if (!isset($swap_sticker_srl) || !isset($swap_list_order))
		{
			return $this->createObject(-1, 'msg_exception_process');
		}

		$args2 = new stdClass();
		$args2->member_srl = $member_srl;
		$args2->sticker_srl = $sticker_srl;
		$args2->list_order = $list_order;
		$args2->swap_list_order = $swap_list_order;
		$output = executeQuery('sticker.updateStickerBuyOrder', $args2);

		$args3 = new stdClass();
		$args3->member_srl = $member_srl;
		$args3->sticker_srl = $swap_sticker_srl;
		$args3->list_order = $swap_list_order;
		$args3->swap_list_order = $list_order;
		$output = executeQuery('sticker.updateStickerBuyOrder', $args3);

		$this->setMessage('success_moved');
	}

	function procStickerFileDelete()
	{
		$sticker_srl = Context::get('sticker_srl');
		$no = Context::get('no');

		$logged_info = Context::get('logged_info');
		if (!$logged_info)
		{
			return $this->createObject(-1, 'msg_invalid_access');
		}

		if (!$sticker_srl || !$no)
		{
			return $this->createObject(-1, 'msg_unknown_image');
		}
		else if ($no > $this->module_config->maxUploads || $no <= $this->module_config->minUploads)
		{
			return $this->createObject(-1, 'msg_invalid_image');
		}

		$output = $this->_getStickerFile($sticker_srl, $no);
		if (empty($output))
		{
			return $this->createObject(-1, 'msg_unknown_image');
		}

		if (!($output->member_srl == $logged_info->member_srl || $this->grant->manager || $logged_info->is_admin === "Y"))
		{
			return $this->createObject(-1, 'msg_invalid_access');
		}

		if (!($logged_info->is_admin == 'Y' || $this->grant->manager))
		{
			$args1 = new stdClass();
			$args1->sticker_srl = $sticker_srl;
			$output1 = executeQuery('sticker.getSticker', $args1);
			if (!$output1->toBool())
			{

				return $output1;

			}
			if (empty($output1->data))
			{
				return $this->createObject(-1, 'msg_invalid_image');
			}

			$sticker_status = $output1->data->status;
			if ($sticker_status == "PUBLIC")
			{
				if ($this->module_config->public_modify != "Y")
				{
					return $this->createObject(-1, 'msg_modify_denied');
				}
			}
			else if ($sticker_status == "CHECK")
			{
				if ($this->module_config->check_modify != "Y")
				{
					return $this->createObject(-1, 'msg_modify_denied');
				}
			}
			else if ($sticker_status == "PAUSE")
			{
				if ($this->module_config->pause_modify != "Y")
				{
					return $this->createObject(-1, 'msg_modify_denied');
				}
			}
			else if ($sticker_status == "STOP")
			{
				return $this->createObject(-1, 'msg_modify_denied');
			}
			else
			{
				return $this->createObject(-1, 'invalid_status_sticker');
			}

			if ($this->module_config->limit_modify_buy && $output1->data->bought_count >= $this->module_config->limit_modify_buy)
			{
				return $this->createObject(-1, 'msg_modify_denied');
			}
		}

		$this->_deleteStickerFile($sticker_srl, $output->file_srl);

		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$args->uploaded_count = $this->_getStickerFileCount($sticker_srl);
		$output = executeQuery("sticker.updateStickerUploadedCount", $args);

		$this->setMessage('success_deleted');
	}


	function procStickerDelete()
	{
		$logged_info = Context::get('logged_info');
		if (!$logged_info)
		{
			return $this->createObject(-1, 'msg_invalid_access');
		}

		$sticker_srl = Context::get('sticker_srl');
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$output = executeQuery('sticker.getSticker', $args);
		if (!$output->toBool())
		{
			return $output;
		}

		if (empty($output->data))
		{
			return $this->createObject(-1, 'msg_invalid_sticker');
		}
		if (!($logged_info->member_srl == $output->data->member_srl || $this->grant->manager || $logged_info->is_admin === "Y"))
		{
			return $this->createObject(-1, 'msg_invalid_access');
		}

		if (!($logged_info->is_admin == 'Y' || $this->grant->manager))
		{
			$sticker_status = $output->data->status;
			if ($sticker_status == "PUBLIC")
			{
				if ($this->module_config->public_delete != "Y")
				{
					return $this->createObject(-1, 'msg_delete_denied');
				}
			}
			else if ($sticker_status == "CHECK")
			{
				if ($this->module_config->check_delete != "Y")
				{
					return $this->createObject(-1, 'msg_delete_denied');
				}
			}
			else if ($sticker_status == "PAUSE")
			{
				if ($this->module_config->pause_delete != "Y")
				{
					return $this->createObject(-1, 'msg_delete_denied');
				}
			}
			else if ($sticker_status == "STOP")
			{
				return $this->createObject(-1, 'msg_delete_denied');
			}
			else
			{
				return $this->createObject(-1, 'invalid_status_sticker');
			}

			if ($this->module_config->limit_delete_buy && $output->data->bought_count >= $this->module_config->limit_delete_buy)
			{
				return $this->createObject(-1, 'msg_delete_denied');
			}
		}


		$args->type = "deleteSticker";
		$this->insertStickerLog($args);

		$this->_deleteSticker($sticker_srl);
		$this->_deleteStickerFiles($sticker_srl);
		$this->_deleteStickerBuyByStickerSrl($sticker_srl);

		$this->setMessage('success_deleted');

		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'mid', Context::get('mid'), 'act', '', 'sticker_srl', '');
		$this->setRedirectUrl($returnUrl);
	}


	function procStickerBuyDelete()
	{

		$logged_info = Context::get('logged_info');
		if (!$logged_info)
		{
			return $this->createObject(-1, 'msg_invalid_access');
		}

		$sticker_srl = Context::get('sticker_srl');

		$oStickerModel = StickerModel::getInstance();
		$is_bougth = $oStickerModel->checkBuySticker($logged_info->member_srl, $sticker_srl);
		if (!$is_bougth)
		{
			return $this->createObject(-1, 'sticker was not exist');
		}
		$args = new stdClass();
		$args->member_srl = $logged_info->member_srl;
		$args->sticker_srl = $sticker_srl;
		$args->type = "deleteBuySticker";
		$this->insertStickerLog($args);
		$this->_deleteStickerBuyByMemberSrl($logged_info->member_srl, $sticker_srl);

		$this->setMessage('success_deleted');

	}


	function procStickerInsert()
	{
		if (!(extension_loaded('gd') && function_exists('gd_info')))
		{
			return $this->createObject(-1, 'GD_library_is_not_installed');
		}

		$oModuleModel = ModuleModel::getInstance();	
		$module_info = $oModuleModel->getModuleInfoByMid("sticker");

		$obj = Context::getRequestVars();

		$title = Context::get('title');
		$content = Context::get('content');

		$sticker_srl = Context::get('sticker_srl');
		$logged_info = Context::get('logged_info');

		if (!$logged_info)
		{
			return $this->createObject(-1, 'msg_invalid_access');
		}

		// 업로드된 파일을 확인하고 용량과 형식 정보를 채운다.
		foreach ($obj as $key => $value)
		{
			if (!preg_match('/^sticker_(?:main_file|file(?:_[0-9]+)?)$/', $key))
			{
				continue;
			}

			$files = $key === 'sticker_file' ? $value : array($value);
			if (!is_array($files))
			{
				return $this->createObject(-1, 'file transfer error');
			}

			foreach ($files as $index => $file)
			{
				if (!is_array($file) || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name']))
				{
					return $this->createObject(-1, 'file transfer error');
				}
				$files[$index]['size'] = filesize($file['tmp_name']);
				$files[$index]['type'] = Rhymix\Framework\MIME::getContentType($file['tmp_name']);
			}
			$obj->{$key} = $key === 'sticker_file' ? $files : $files[0];
		}

		if ($sticker_srl)
		{

			$args = new stdClass();
			$args->sticker_srl = $sticker_srl;
			$output = executeQueryArray('sticker.getSticker', $args);

			if (!$output->toBool())
			{
				return $output;
			}

			if (!empty($output->data))
			{

				if (!($logged_info->member_srl == $output->data[0]->member_srl || $this->grant->manager || $logged_info->is_admin === "Y"))
				{
					return $this->createObject(-1, 'msg_invalid_access');
				}

				if (!$this->grant->upload)
				{
					return $this->createObject(-1, 'msg_access_denied');
				}

				if (!($logged_info->is_admin == 'Y' || $this->grant->manager))
				{
					$sticker_status = $output->data[0]->status;
					if ($sticker_status == "PUBLIC")
					{
						if ($this->module_config->public_modify != "Y")
						{
							return $this->createObject(-1, 'msg_modify_denied');
						}
					}
					else if ($sticker_status == "CHECK")
					{
						if ($this->module_config->check_modify != "Y")
						{
							return $this->createObject(-1, 'msg_modify_denied');
						}
					}
					else if ($sticker_status == "PAUSE")
					{
						if ($this->module_config->pause_modify != "Y")
						{
							return $this->createObject(-1, 'msg_modify_denied');
						}
					}
					else if ($sticker_status == "STOP")
					{
						return $this->createObject(-1, 'msg_modify_denied');
					}
					else
					{
						return $this->createObject(-1, 'invalid_status_sticker');
					}

					if ($this->module_config->limit_modify_buy && $output->data[0]->bought_count >= $this->module_config->limit_modify_buy)
					{
						return $this->createObject(-1, 'msg_modify_denied');
					}
				}

				return $this->_updateSticker($obj, $output->data[0]);
			}
		}

		if (!$this->grant->upload)
		{
			return $this->createObject(-1, 'msg_access_denied');
		}

		// 제목 유무 체크
		if (empty($obj->title))
		{
			return $this->createObject(-1, 'unknown title');
		}

		//빈 내용인지 체크
		if (empty($obj->content))
		{
			return $this->createObject(-1, 'unknown content');
		}

		//포인트 체크
		if ($this->module_config->minPoint == $this->module_config->maxPoint)
		{
			$obj->price = $this->module_config->minPoint;
		}
		else
		{

			if (!isset($obj->price) || $obj->price > $this->module_config->maxPoint || $obj->price < $this->module_config->minPoint)
			{
				return $this->createObject(-1, 'point error');
			}

		}

		//파일 체크
		//파일이 존재하지 않을 시
		if (empty($obj->sticker_main_file) || empty($obj->sticker_file))
		{
			return $this->createObject(-1, 'file is not exist');
		}
		else
		{ //존재 할 때 파일 갯수와 용량, 확장자 체크

			$sticker_count = count($obj->sticker_file);
			$sticker_accu_size = 0;
			$sticker_mime_type = array('image/jpeg', 'image/gif', 'image/png');
			$file_size = $this->module_config->file_size << 10;
			$file_size_all = $this->module_config->file_size_all << 10;

			if ($sticker_count < $this->module_config->minUploads)
			{
				return $this->createObject(-1, 'file_is_not_enough');
			}

			if ($sticker_count > $this->module_config->maxUploads)
			{
				return $this->createObject(-1, 'file_count_is_over_limit');
			}

			if ($obj->sticker_main_file['error'] != 0)
			{
				return $this->createObject(-1, 'file transfer error');
			}

			if ($obj->sticker_main_file['size'] > $file_size)
			{
				return $this->createObject(-1, 'exceed file size');
			}

			if (!in_array($obj->sticker_main_file['type'], $sticker_mime_type))
			{
				return $this->createObject(-1, 'unknown file extension');
			}

			foreach ($obj->sticker_file as $value)
			{

				if ($value['error'] != 0)
				{
					return $this->createObject(-1, 'file transfer error');
				}

				$sticker_accu_size += $value['size'];
				if ($value['size'] > $file_size)
				{
					return $this->createObject(-1, 'exceed file size');
				}
				if ($sticker_accu_size > $file_size_all)
				{
					return $this->createObject(-1, 'exceed files size');
				}

				if (!in_array($value['type'], $sticker_mime_type))
				{
					return $this->createObject(-1, 'unknown file extension');
				}
			}

		}

		$date = $this->module_config->start_time;
		$sequence = getNextSequence();

		$module_srl = $module_info->module_srl;
		$sticker_srl = $sequence;
		$file_count = 0;

		//sticker_main_file
		$oFileController = FileController::getInstance();
		$output = $oFileController->insertFile($obj->sticker_main_file, $module_srl, $sticker_srl, 0, true);
		if (!$output->toBool())
		{
			return $output;
		}
		else
		{
			$convert = $this->_insertImage($sticker_srl, $output->get('file_srl'), $output->get('uploaded_filename'), $output->get('source_filename'), $file_count);

			//정상적인 이미지 파일이 아닐 시
			if ($convert === false)
			{
				$this->_deleteStickerFiles($sticker_srl);
				return $this->createObject(-1, 'unknown file extension');
			}
			else if ($convert === ImageProcessor::CODE_IMAGE_TOO_SMALL)
			{
				$this->_deleteStickerFiles($sticker_srl);
				return $this->createObject(-1, 'image size is too small');
			}
			else if ($convert === ImageProcessor::CODE_IMAGE_TOO_LARGE)
			{
				$this->_deleteStickerFiles($sticker_srl);
				return $this->createObject(-1, 'image resolution or frame count is too big');
			}
		}

		//sticker_file
		foreach ($obj->sticker_file as $value)
		{
			$output = $oFileController->insertFile($value, $module_srl, $sticker_srl, 0, true);
			if (!$output->toBool())
			{
				return $output;
			}
			else
			{
				$convert = $this->_insertImage($sticker_srl, $output->get('file_srl'), $output->get('uploaded_filename'), $output->get('source_filename'), $file_count);

				//정상적인 이미지 파일이 아닐 시
				if ($convert === false)
				{
					$this->_deleteStickerFiles($sticker_srl);
					return $this->createObject(-1, 'unknown file extension');
				}
				else if ($convert === ImageProcessor::CODE_IMAGE_TOO_SMALL)
				{
					$this->_deleteStickerFiles($sticker_srl);
					return $this->createObject(-1, 'image size is too small');
				}
				else if ($convert === ImageProcessor::CODE_IMAGE_TOO_LARGE)
				{
					$this->_deleteStickerFiles($sticker_srl);
					return $this->createObject(-1, 'image resolution or frame count is too big');
				}
			}

		}

		$end_date = null;
		if ($this->module_config->sale_end_date)
		{
			$end_date = date("YmdHis", mktime(date('H'), date('i'), date('s'), date('m'), date('d') + $this->module_config->sale_end_date, date('Y')));
		}
		$exptime = $this->module_config->use_date && $this->module_config->use_date > 0 ? $this->module_config->use_date : null;
		$buy_limit = $this->module_config->sale_limit && $this->module_config->sale_limit > 0 ? $this->module_config->sale_limit : null;

		//insert sticker document
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$args->member_srl = $logged_info->member_srl;
		$args->nick_name = $logged_info->nick_name;
		$args->category_srl = 0;
		$args->title = cut_str(trim(htmlspecialchars(strip_tags($obj->title), ENT_QUOTES, 'UTF-8', false)), 100);
		$args->tag = cut_str(htmlspecialchars(strip_tags((string)($obj->tags ?? '')), ENT_QUOTES, 'UTF-8', false), 150);
		$args->content = Rhymix\Framework\Filters\HTMLFilter::clean((string) $obj->content);
		$args->uploaded_count = $file_count;
		$args->end_date = $end_date;
		$args->price = $obj->price;
		$args->buy_limit = $buy_limit;
		$args->exptime = $exptime;
		$args->ipaddress = $_SERVER['REMOTE_ADDR'];
		$args->last_update = $date;
		$args->last_updater = $logged_info->nick_name;
		$args->list_order = $sequence * -1;
		$args->regdate = $date;
		$args->status = $this->module_config->before_test == "N" ? "PUBLIC" : "CHECK";

		$output = executeQuery('sticker.insertSticker', $args);
		if (!$output->toBool())
		{
			return $output;
		}
		$this->_updateFileStatus($sticker_srl); //sicker_srl;

		if ($this->module_config->upload_charge > 0 && !$this->grant->manager)
		{
			$oPointController = PointController::getInstance();
			$oPointController->setPoint($logged_info->member_srl, $this->module_config->upload_charge, 'minus');
		}

		$args->type = "insertSticker";
		unset($args->content);
		$this->insertStickerLog($args);

		$this->setMessage('success_saved');

		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'mid', 'sticker', 'sticker_srl', $sticker_srl);

		$this->setRedirectUrl($returnUrl);
	}


	function _updateSticker($obj, $sticker)
	{
		$logged_info = Context::get('logged_info');

		// 제목 유무 체크
		if (empty($obj->title))
		{
			return $this->createObject(-1, 'unknown title');
		}

		//빈 내용인지 체크
		if (empty($obj->content))
		{
			return $this->createObject(-1, 'unknown content');
		}

		//포인트 체크
		if ($this->module_config->minPoint == $this->module_config->maxPoint)
		{
			$obj->price = $this->module_config->minPoint;
		}
		else
		{
			if (!isset($obj->price) || $obj->price > $this->module_config->maxPoint || $obj->price < $this->module_config->minPoint)
			{
				return $this->createObject(-1, 'point error');
			}
		}

		$oModuleModel = ModuleModel::getInstance();
		$module_info = $oModuleModel->getModuleInfoByMid("sticker");

		$sticker_srl = $sticker->sticker_srl;

		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$args->order_type = 'asc';
		$output = executeQueryArray('sticker.getFiles', $args);

		$file_size_accm = 0;
		foreach ($output->data as $value)
		{
			$file_size_accm += $value->file_size;
		}

		// 사전 검토를 사용하면 승인된 스티커의 이미지를 바꿀 때 다시 검토를 받는다.
		// 상태는 이미지를 처리하기 전에 바꿔야 한다.
		if ($this->module_config->before_test !== 'N' && $sticker->status === 'PUBLIC' && $logged_info->is_admin !== 'Y' && !$this->grant->manager
			&& preg_grep('/^sticker_(?:main_file|file_[0-9]+)$/', array_keys((array)$obj)))
		{
			$sticker->status = 'CHECK';
			$status_output = executeQuery('sticker.updateStickerStatus', array('sticker_srl' => $sticker_srl, 'status' => $sticker->status));
			if (!$status_output->toBool())
			{
				return $status_output;
			}
		}

		$sticker_file = $output->data;
		$sticker_mime_type = array('image/jpeg', 'image/gif', 'image/png');
		$file_size = $this->module_config->file_size << 10;
		$file_size_all = $this->module_config->file_size_all << 10;

		$module_srl = $module_info->module_srl;
		$date = $this->module_config->start_time;
		$sequence = getNextSequence();

		$oFileController = FileController::getInstance();

		if (!empty($obj->sticker_main_file))
		{
			$main_image_info = null;
			foreach ($sticker_file as $value)
			{
				if ($value->no == '0')
				{
					$main_image_info = $value;
					break;
				}
			}

			if ($main_image_info == null)
			{
				$args = new stdClass();
				$args->sticker_srl = $sticker->sticker_srl;
				$args->no = 0;
				$output = executeQuery('sticker.getStickerByNo', $args);
				if (!$output->toBool())
				{
					return $output;
				}

				$main_image_info = $output->data;
				$main_image_info->file_size = 0;
			}

			if ($obj->sticker_main_file['error'] != 0)
			{
				return $this->createObject(-1, 'file transfer error');
			}

			if ($obj->sticker_main_file['size'] > $file_size)
			{
				return $this->createObject(-1, 'exceed file size');
			}

			if ($file_size_accm > $file_size_all - $main_image_info->file_size)
			{
				return $this->createObject(-1, 'exceed files size');
			}

			$file_size_accm = $file_size_accm - $main_image_info->file_size + $obj->sticker_main_file['size'];

			if (!in_array($obj->sticker_main_file['type'], $sticker_mime_type))
			{
				return $this->createObject(-1, 'unknown file extension');
			}

			//update sticker

			$output = $oFileController->insertFile($obj->sticker_main_file, $module_srl, $sticker_srl, 0, true);
			if (!$output->toBool())
			{
				return $output;
			}
			else
			{
				$convert = $this->_updateImage($main_image_info, $output->get('file_srl'), $output->get('uploaded_filename'), $output->get('source_filename'));
				if ($convert === true)
				{
					$this->_updateFileStatus($sticker_srl);
				}
				else if ($convert === ImageProcessor::CODE_IMAGE_TOO_SMALL)
				{
					$this->_deleteFile($output->get('file_srl'));
					return $this->createObject(-1, 'image size is too small');
				}
				else if ($convert === false)
				{
					$this->_deleteFile($output->get('file_srl'));
					return $this->createObject(-1, 'unknown file extension');
				}
				else if ($convert === ImageProcessor::CODE_IMAGE_TOO_LARGE)
				{
					$this->_deleteFile($output->get('file_srl'));
					return $this->createObject(-1, 'image resolution or frame count is too big');
				}
			}
		}

		for ($i = 1; $i <= $this->module_config->maxUploads; $i++)
		{
			$stk = $obj->{"sticker_file_" . $i} ?? null;
			if ($stk)
			{
				if ($stk['error'] != 0)
				{
					return $this->createObject(-1, 'file transfer error');
				}

				if (!in_array($stk['type'], $sticker_mime_type))
				{
					return $this->createObject(-1, 'unknown file extension');
				}

				$image_info = null;
				// 이미지가 이미 존재하는지 체크
				foreach ($sticker_file as $value)
				{
					if ($value->no == $i)
					{
						$image_info = $value;
						break;
					}
				}

				//이미 존재한다면 업데이트
				if ($image_info)
				{
					if ($stk['size'] > $file_size)
					{
						return $this->createObject(-1, 'exceed file size');
					}

					$file_size_accm = $file_size_accm - $image_info->file_size + $stk['size'];
					if ($file_size_accm > $file_size_all)
					{
						return $this->createObject(-1, 'exceed files size');
					}

					$output = $oFileController->insertFile($stk, $module_srl, $sticker_srl, 0, true);

					if (!$output->toBool())
					{
						return $output;
					}
					else
					{
						$convert = $this->_updateImage($image_info, $output->get('file_srl'), $output->get('uploaded_filename'), $output->get('source_filename'));
						if ($convert === true)
						{
							$this->_updateFileStatus($sticker_srl);
						}
						else if ($convert === ImageProcessor::CODE_IMAGE_TOO_SMALL)
						{
							$this->_deleteFile($output->get('file_srl'));
							return $this->createObject(-1, 'image size is too small');
						}
						else if ($convert === false)
						{
							$this->_deleteFile($output->get('file_srl'));
							return $this->createObject(-1, 'unknown file extension');
						}
						else if ($convert === ImageProcessor::CODE_IMAGE_TOO_LARGE)
						{
							$this->_deleteFile($output->get('file_srl'));
							return $this->createObject(-1, 'image resolution or frame count is too big');
						}
					}

					//존재하지 않을때
				}
				else
				{
					//file모듈에만 없을 수 있으므로 sticker_files테이블 검색

					$args = new stdClass();
					$args->sticker_srl = $sticker->sticker_srl;
					$args->no = $i;
					$output = executeQuery('sticker.getStickerByNo', $args);
					if (!$output->toBool())
					{
						return $output;
					}
					$image_info = $output->data;

					if ($stk['size'] > $file_size)
					{
						return $this->createObject(-1, 'exceed file size');
					}

					$file_size_accm += $stk['size'];
					if ($file_size_accm > $file_size_all)
					{
						return $this->createObject(-1, 'exceed files size');
					}

					//데이터가 존재한다!
					if (!empty($image_info))
					{
						$image_info->file_size = 0;

						$output = $oFileController->insertFile($stk, $module_srl, $sticker_srl, 0, true);
						if (!$output->toBool())
						{
							return $output;
						}
						else
						{
							$convert = $this->_updateImage($image_info, $output->get('file_srl'), $output->get('uploaded_filename'), $output->get('source_filename'));
							if ($convert === true)
							{
								$this->_updateFileStatus($sticker_srl);
							}
							else if ($convert === ImageProcessor::CODE_IMAGE_TOO_SMALL)
							{
								$this->_deleteFile($output->get('file_srl'));
								return $this->createObject(-1, 'image size is too small');
							}
							else if ($convert === false)
							{
								$this->_deleteFile($output->get('file_srl'));
								return $this->createObject(-1, 'unknown file extension');
							}
							else if ($convert === ImageProcessor::CODE_IMAGE_TOO_LARGE)
							{
								$this->_deleteFile($output->get('file_srl'));
								return $this->createObject(-1, 'image resolution or frame count is too big');
							}
						}

					}
					else
					{ // 없는 데이터. 업데이트가 아닌 새로 업로드

						$output = $oFileController->insertFile($stk, $module_srl, $sticker_srl, 0, true);
						if (!$output->toBool())
						{
							return $output;
						}
						else
						{
							$convert = $this->_insertImage($sticker_srl, $output->get('file_srl'), $output->get('uploaded_filename'), $output->get('source_filename'), $i, true);

							//정상적인 이미지 파일이 아닐 시
							if ($convert === true)
							{
								$this->_updateFileStatus($sticker_srl);
							}
							else if ($convert === false)
							{
								$this->_deleteFile($output->get('file_srl'));
								return $this->createObject(-1, 'unknown file extension');
							}
							else if ($convert === ImageProcessor::CODE_IMAGE_TOO_SMALL)
							{
								$this->_deleteFile($output->get('file_srl'));
								return $this->createObject(-1, 'image size is too small');
							}
							else if ($convert === ImageProcessor::CODE_IMAGE_TOO_LARGE)
							{
								$this->_deleteFile($output->get('file_srl'));
								return $this->createObject(-1, 'image resolution or frame count is too big');
							}
						}
					}
				} // if($image_info)
			} // END FOR
		}

		$file_count = $this->_getStickerFileCount($sticker_srl);

		$tag = $this->_checkCorrectTag(cut_str(htmlspecialchars(strip_tags((string)($obj->tags ?? '')), ENT_QUOTES, 'UTF-8', false), 150));

		//insert sticker document
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$args->category_srl = 0;
		$args->title = cut_str(htmlspecialchars(strip_tags($obj->title), ENT_QUOTES, 'UTF-8', false), 100);
		$args->tag = $tag;
		$args->content = Rhymix\Framework\Filters\HTMLFilter::clean((string) $obj->content);
		$args->uploaded_count = $file_count;
		$args->price = $obj->price;
		$args->last_update = $date;
		$args->last_updater = $logged_info->nick_name;
		$args->list_order = $sequence * -1;
		$args->status = $sticker->status;

		$output = executeQuery('sticker.updateSticker', $args);
		if (!$output->toBool())
		{
			return $output;
		}

		$args->type = "updateSticker";
		unset($args->content);
		$this->insertStickerLog($args);

		$this->setMessage('success_saved');
		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'mid', 'sticker', 'sticker_srl', $sticker_srl);
		$this->setRedirectUrl($returnUrl);

	}

	//convert and insert
	function _insertImage($sticker_srl, $file_srl, $uploaded_filename, $source_filename, &$file_count, $is_update = false)
	{
		$validated = ImageProcessor::validate($uploaded_filename, $source_filename, $this->module_config);
		if ($validated === false || $validated === ImageProcessor::CODE_IMAGE_TOO_SMALL || $validated === ImageProcessor::CODE_IMAGE_TOO_LARGE)
		{
			return $validated;
		}

		$no = $is_update ? $file_count : $file_count++;

		if (config('queue.enabled') && !defined('RXQUEUE_CRON'))
		{
			$this->_insertSickerFile($sticker_srl, $file_srl, $validated->source_filename, $uploaded_filename, $no);
			$this->_queueImageProcessing($sticker_srl, $file_srl, $file_srl, $uploaded_filename, $validated->source_filename);
			return true;
		}

		$result = ImageProcessor::process($uploaded_filename, $validated, $this->module_config);
		if ($result === false)
		{
			return false;
		}

		ImageProcessor::finalizeFile($file_srl, $result);
		$this->_insertSickerFile($sticker_srl, $file_srl, $result->source_filename, $result->url, $no);
		ImageProcessor::deleteOriginalGif($result);

		return true;
	}

	/**
	 * 리사이즈/변환(후처리)을 큐에 넘긴다. 큐 워커는 별도 요청이므로 업로더의 Context가
	 * 없다 - ImageProcessor::processAsync()가 필요로 하는 값을 여기서 모두 채워 넘긴다.
	 */
	function _queueImageProcessing($sticker_srl, $sticker_file_srl, $file_srl, $uploaded_filename, $source_filename)
	{
		$logged_info = Context::get('logged_info');

		Queue::addTask(ImageProcessor::class . '::processAsync', (object)[
			'sticker_srl' => $sticker_srl,
			'sticker_file_srl' => $sticker_file_srl,
			'file_srl' => $file_srl,
			'member_srl' => $logged_info->member_srl,
			'uploaded_filename' => $uploaded_filename,
			'source_filename' => $source_filename,
			'regdate' => $this->module_config->start_time,
		]);
	}

	function _updateImage($origin_obj, $file_srl, $uploaded_filename, $source_filename)
	{ // origin file, change, changed, changed
		if (!$file_srl || !$uploaded_filename || !$source_filename)
		{
			return false;
		}

		$validated = ImageProcessor::validate($uploaded_filename, $source_filename, $this->module_config);
		if ($validated === false || $validated === ImageProcessor::CODE_IMAGE_TOO_SMALL || $validated === ImageProcessor::CODE_IMAGE_TOO_LARGE)
		{
			return $validated;
		}

		if (config('queue.enabled') && !defined('RXQUEUE_CRON'))
		{
			//sticker_files테이블 갱신전 기존 파일 삭제
			$this->_deleteFile($origin_obj->file_srl);
			$this->_updateStickerFileInfo($origin_obj->sticker_file_srl, $file_srl, $validated->source_filename, $uploaded_filename, $origin_obj->no);
			$this->_queueImageProcessing($origin_obj->sticker_srl, $origin_obj->sticker_file_srl, $file_srl, $uploaded_filename, $validated->source_filename);
			return true;
		}

		$result = ImageProcessor::process($uploaded_filename, $validated, $this->module_config);
		if ($result === false)
		{
			return false;
		}

		ImageProcessor::finalizeFile($file_srl, $result);

		//sticker_files테이블 갱신전 기존 파일 삭제
		$this->_deleteFile($origin_obj->file_srl);
		$this->_updateStickerFileInfo($origin_obj->sticker_file_srl, $file_srl, $result->source_filename, $result->url, $origin_obj->no);
		ImageProcessor::deleteOriginalGif($result);

		return true;
	}

	function _updateStickerFileInfo($sticker_file_srl, $file_srl, $file_name, $url, $no)
	{
		$logged_info = Context::get('logged_info');
		if (!$logged_info)
		{
			return false;
		}

		$args = new stdClass();
		$args->sticker_file_srl = $sticker_file_srl;
		$args->member_srl = $logged_info->member_srl;
		$args->file_srl = $file_srl;
		$args->file_name = cut_str(htmlspecialchars($file_name, ENT_QUOTES, 'UTF-8', false), 60);
		$args->url = $url;
		$args->regdate = $this->module_config->start_time;
		$output = executeQuery('sticker.updateStickerFile', $args);

		return $output;

	}

	function updateReadedCount($oSticker)
	{
		if (isCrawler())
		{
			return false;
		}
		$sticker_srl = $oSticker->sticker_srl;
		$member_srl = $oSticker->member_srl;
		$logged_info = Context::get('logged_info');
		if (!empty($_SESSION['readed_sticker'][$sticker_srl]))
		{
			return false;
		}

		if ($oSticker->ipaddress == $_SERVER['REMOTE_ADDR'])
		{
			$_SESSION['readed_sticker'][$sticker_srl] = true;
			return false;
		}

		if ($logged_info && $logged_info->member_srl == $member_srl)
		{
			$_SESSION['readed_sticker'][$sticker_srl] = true;
			return false;
		}

		$args = new stdClass;
		$args->sticker_srl = $sticker_srl;
		$output = executeQuery('sticker.updateReadedCount', $args);

		$_SESSION['readed_sticker'][$sticker_srl] = true;
		$oSticker->readed_count += 1;

		return true;

	}

	function _insertSickerFile($sticker_srl, $file_srl, $file_name, $url, $no)
	{
		$logged_info = Context::get('logged_info');
		if (!$logged_info)
		{
			return false;
		}

		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$args->sticker_file_srl = $file_srl;
		$args->member_srl = $logged_info->member_srl;
		$args->file_srl = $file_srl;
		$args->file_name = cut_str(htmlspecialchars($file_name, ENT_QUOTES, 'UTF-8', false), 60);
		$args->no = $no; //00 main, 01~ sub
		$args->url = $url;
		$args->regdate = $this->module_config->start_time;
		$output = executeQuery('sticker.insertStickerFile', $args);

		return $output;
	}

	function insertStickerLog($obj, $sequence = false)
	{
		$logged_info = Context::get('logged_info');
		$idx = $sequence ? $sequence : getNextSequence();
		$sticker_srl = empty($obj->sticker_srl) ? 0 : $obj->sticker_srl;
		$sticker_file_srl = empty($obj->sticker_file_srl) ? null : $obj->sticker_file_srl;
		if(!empty($obj->member_srl))
		{
			$member_srl = $obj->member_srl;
		}
		else if($logged_info)
		{
			$member_srl = $logged_info->member_srl;
		}
		else
		{
			$member_srl = 0;
		}

		$type = empty($obj->type) ? null : $obj->type;
		$comment_srl = empty($obj->comment_srl) ? null : $obj->comment_srl;
		$document_srl = empty($obj->document_srl) ? null : $obj->document_srl;
		$content = empty($obj->content) ? null : $obj->content;
		if(!empty($obj->point))
		{
			$point = $obj->point;
		}
		else if(!empty($obj->use_point))
		{
			$point = $obj->use_point;
		}
		else if(!empty($obj->price))
		{
			$point = $obj->price;
		}
		else
		{
			$point = null;
		}
		$ipaddress = empty($obj->ipaddress) ? $_SERVER['REMOTE_ADDR'] : $obj->ipaddress;
		$regdate = empty($obj->regdate) ? date("YmdHis") : $obj->regdate;

		if (!$type)
		{
			return false;
		}

		$args = new stdClass();
		$args->idx = $idx;
		$args->sticker_srl = $sticker_srl;
		$args->sticker_file_srl = $sticker_file_srl;
		$args->member_srl = $member_srl;
		$args->type = $type;
		$args->comment_srl = $comment_srl;
		$args->document_srl = $document_srl;
		$args->content = $content;    // Hack 태그가 심겨져있을 수 있으니 스킨단에서 철저히 확인 후 사용 할 것.
		$args->point = $point;
		$args->ipaddress = $ipaddress;
		$args->regdate = $regdate;
		$output = executeQuery('sticker.insertStickerLog', $args);
		if (!$output->toBool())
		{
			return $output;
		}

		return true;
	}

	function _setBuyMemberPoint($sticker_member_srl, $member_srl, $price = 0)
	{
		$oPointController = \PointController::getInstance();
		$return_percent = $this->module_config->returnPoint;
		//판매자 포인트 설정
		if ($return_percent > 0 && $return_percent <= 100)
		{
			$output = $oPointController->setPoint($sticker_member_srl, $price * $return_percent / 100, 'add');
			if (!$output->toBool())
			{
				return false;
			}
		}

		//구매자 포인트 설정
		$output = $oPointController->setPoint($member_srl, $price, 'minus');

		return $output->toBool();
	}

	function _increaseStickerBuyCount($sticker_srl)
	{
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$output = executeQuery('sticker.updateBoughtCount', $args);
		return !$output->toBool() ? FALSE : TRUE;
	}

	function _increaseStickerUsedCount($sticker_srl, $sticker_file_srl, $member_srl)
	{
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$output = executeQuery('sticker.updateStickerUsedCount', $args);

		$args1 = new stdClass();
		$args1->sticker_file_srl = $sticker_file_srl;
		$output = executeQuery('sticker.updateStickerFileUsedCount', $args1);

		if ($member_srl != 0)
		{
			$args->member_srl = $member_srl;
			$args->date = date("YmdHis");
			$output = executeQuery('sticker.updateStickerBuyUsedCount', $args);
		}
	}


	function _checkFakeSticker($sticker_srl, $sticker_file_srl, $member_srl)
	{
		$oStickerModel = \StickerModel::getInstance();

		$isDefaultSticker = $this->_checkDefaultSticker($sticker_srl);
		if (!$isDefaultSticker)
		{
			$checkBuySticker = $oStickerModel->checkBuySticker($member_srl, $sticker_srl);
			if (!$checkBuySticker)
			{
				return false;
			}
		}

		$args = new stdClass();
		$args->member_srl = $member_srl;
		$args->sticker_file_srl = $sticker_file_srl;
		$output = executeQuery('sticker.getStickerFileByStickerFileSrl', $args);

		// 스티커와 파일 정보가 일치하는지 확인한다.
		return $output->toBool() && !empty($output->data) && (int)$output->data->sticker_srl === (int)$sticker_srl;
	}

	function _checkUsableSticker($sticker_srl)
	{
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$output = executeQuery('sticker.getSticker', $args);
		if (!$output->toBool() || empty($output->data))
		{
			return false;
		}
		$sticker_status = $output->data->status;

		return $sticker_status != "STOP" ? TRUE : FALSE;
	}

	function _checkDefaultSticker($sticker_srl)
	{
		$oStickerModel = \StickerModel::getInstance();

		$module_config = $oStickerModel->getConfig();
		$default_sticker = explode(',', $module_config->default_sticker);

		foreach ($default_sticker as &$value)
		{
			$value = trim($value);
		}

		if (in_array($sticker_srl, $default_sticker))
		{
			return true;
		}

		return false;
	}

	function _checkCorrectTag($tag)
	{
		$tag = preg_replace(array('/^,?\s+?/', '/(,?\s*?,+|,+)/', '/\s+/'), array('', ',', ' '), $tag);
		$tag = explode(',', $tag);
		$iTagCount = count($tag);
		$new_tag = array();
		for ($i = 0; $i < $iTagCount; $i++)
		{
			$is_null = true;
			$new_tag_count = count($new_tag);
			for ($j = 0; $j < $new_tag_count; $j++)
			{
				$trim_tag = trim($tag[$i]);
				if ($tag[$i] && (!$trim_tag || $trim_tag == $new_tag[$j]))
				{
					$is_null = false;
					break;
				}
			}
			if ($is_null)
			{
				array_push($new_tag, trim($tag[$i]));
			}
		}

		$sTag = "";
		$new_tag_count = count($new_tag);
		foreach ($new_tag as $key => $value)
		{
			if (!!trim($value))
			{
				if ($sTag)
				{
					$sTag .= ", ";
				}
				$sTag .= $value;
			}
		}

		return $sTag;
	}

	function _checkBuyStickerToday($member_srl = 0, $sticker_srl = 0)
	{
		$args = new stdClass();
		$args->member_srl = $member_srl;
		$args->sticker_srl = $sticker_srl;
		$args->type = "buySticker,buyStickerAdmin";
		$args->date = date("Ymd");
		$output = executeQuery('sticker.getStickerBuyCheckByDate', $args);
		if (!$output->toBool())
		{
			return false;
		}

		return $output->data->count;
	}

	function _checkStickerInContent($content)
	{
		$content = trim(strip_tags($content));
		if (preg_match('/{@sticker:[0-9]+\|[0-9]+}/i', $content))
		{
			return true;
		}
		return false;
	}

	function _getStickerFile($sticker_srl, $no)
	{
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$args->no = $no;
		$output = executeQuery('sticker.getStickerFileByNo', $args);
		return $output->data;
	}

	function _getStickerFileCount($sticker_srl)
	{
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$output = executeQuery('sticker.getStickerFileCheck', $args);
		return $output->data->count;
	}

	function _getStickerBuyCount($member_srl)
	{
		$args = new stdClass();
		$args->member_srl = $member_srl;
		$output = executeQuery('sticker.getStickerBuyCount', $args);
		return $output->data->count;
	}

	function _getStickerComment($sticker_file_srl)
	{
		$args = new stdClass();
		$args->sticker_file_srl = $sticker_file_srl;
		$output = executeQuery('sticker.getStickerByStickerFileSrl', $args);

		return $output;
	}

	function _getStickerDeleteMsg()
	{
		$oStickerModel = \StickerModel::getInstance();
		$module_config = $oStickerModel->getConfig();
		return $module_config->deleted_sticker;
	}

	function _deleteSticker($sticker_srl)
	{
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$output = executeQuery('sticker.deleteSticker', $args);
	}

	function _deleteStickerFile($sticker_srl, $file_srl)
	{
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$args->file_srl = $file_srl;
		$output = executeQuery('sticker.deleteStickerFileByFileSrl', $args);

		$this->_deleteFile($file_srl);
	}

	function _deleteStickerFiles($sticker_srl)
	{ // file_parent_srl
		$this->_deletePosters(FileModel::getFiles($sticker_srl));

		$oFileController = FileController::getInstance();
		$output = $oFileController->deleteFiles($sticker_srl);

		$this->_deleteStickerFilesDB($sticker_srl);
	}

	/**
	 * MP4 스티커와 같은 이름으로 저장된 포스터(.webp)를 삭제한다.
	 * files 테이블에 등록되지 않은 파일이므로 코어의 파일 삭제로는 지워지지 않는다.
	 */
	function _deletePosters($files)
	{
		foreach ($files as $file)
		{
			$url = $file->uploaded_filename ?? '';
			if (str_ends_with($url, '.mp4'))
			{
				FileHandler::removeFile(substr($url, 0, -4) . '.webp');
			}
		}
	}

	function _deleteFile($file_srl)
	{
		$this->_deletePosters(array(FileModel::getFile($file_srl)));

		$oFileController = FileController::getInstance();
		return $oFileController->deleteFile($file_srl);
	}

	function _deleteTemporaryFile($sticker_main, $sticker_file)
	{

	}

	function _updateFileStatus($sticker_srl)
	{
		$args = new stdClass();
		$args->upload_target_srl = $sticker_srl;
		$args->isvalid = 'Y';
		$output = executeQuery('sticker.updateStickerFileValid', $args);
	}

	function _deleteStickerFilesDB($sticker_srl)
	{
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		executeQuery('sticker.deleteStickerFilesByStickerSrl', $args);
	}

	function _deleteStickerBuyByStickerSrl($sticker_srl)
	{
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		executeQuery('sticker.deleteStickerBuyByStickerSrl', $args);
	}

	function _deleteStickerBuyByMemberSrl($member_srl, $sticker_srl)
	{
		$args = new stdClass();
		$args->member_srl = $member_srl;
		$args->sticker_srl = $sticker_srl;
		$args->date = date("YmdHis");
		$output = executeQuery('sticker.deleteStickerBuyByMemberSrl', $args);

		return $output;
	}

}

/* End of file sticker.controller.php */
/* Location: ./modules/sticker/sticker.controller.php */
