<?php

namespace Rhymix\Modules\Sticker\Controllers;

use sticker;
use StickerModel;

/**
 * 리소스 모듈
 *
 * Copyright (c) Waterticket
 *
 * Generated with https://www.poesis.dev/tools/rxmodulegen
 */
class EventHandlers extends sticker
{
	/**
	 * 알림에 저장되는 스티커 표식. 치환되지 않더라도 HTML 주석은 보이지 않으므로 [스티커]만 표시된다.
	 */
	protected const NOTIFY_MARKER_REGEXP = '/\[스티커\]<!--StickerNotify\(([0-9]+),([0-9]+)\)-->/u';

	public function beforeInsertNotify($obj)
	{
		$config = StickerModel::getInstance()->getConfig();
		if ($config->use !== 'Y' || empty($obj->target_summary) || !preg_match('/{@sticker:[0-9]+\|[0-9]+}/i', $obj->target_summary))
		{
			return;
		}

		if (($config->notify_message_type ?? 'text') === 'none')
		{
			return;
		}

		// 스티커 댓글은 등록 시 사용 권한을 검사하고 본문 전체를 코드로 교체하므로, 요약문 전체가 코드인 댓글 알림만 미디어로 표시한다.
		// 게시글에 달린 댓글은 type=D, target_type=C이고, 대댓글/댓글 추천/댓글 멘션/관리자 알림 등은 type=C이다.
		if ($config->notify_message_type === 'media' && ($obj->type === 'C' || $obj->target_type === 'C') && preg_match('/^{@sticker:([0-9]+)\|([0-9]+)}$/i', $obj->target_summary, $matches))
		{
			$obj->target_summary = sprintf('[스티커]<!--StickerNotify(%d,%d)-->', $matches[1], $matches[2]);
			return;
		}

		$obj->target_summary = preg_replace('/{@sticker:[0-9]+\|[0-9]+}/i', '[스티커]', $obj->target_summary);
	}

	/**
	 * DB 저장 직후, 푸시/SMS/메일 발송 전에 호출된다. 외부 발송 문구에는 표식을 남기지 않는다.
	 */
	public function afterInsertNotify($obj)
	{
		if (!empty($obj->target_summary))
		{
			$obj->target_summary = preg_replace(self::NOTIFY_MARKER_REGEXP, '[스티커]', $obj->target_summary);
		}
	}

	/**
	 * 알림센터 "더보기" JSON 응답의 알림 문구를 치환한다. HTML 응답은 display 트리거에서 처리한다.
	 */
	public function beforeLayout($oModule)
	{
		if (($oModule->act ?? '') !== 'getMyNotifyListTpl')
		{
			return;
		}

		foreach ($oModule->get('list')->data ?? [] as $item)
		{
			$item->text = $this->replaceNotifyMarkers((string)$item->text);
		}
	}

	/**
	 * 알림 표식을 실제 스티커 이미지 또는 동영상으로 치환한다.
	 */
	public function replaceNotifyMarkers(string $content): string
	{
		$oStickerModel = StickerModel::getInstance();
		$config = $oStickerModel->getConfig();
		if (!str_contains($content, '<!--StickerNotify(') || ($config->use ?? 'N') !== 'Y' || ($config->notify_message_type ?? 'text') !== 'media' || !empty($_COOKIE['txtmode']))
		{
			return $content;
		}

		return preg_replace_callback(self::NOTIFY_MARKER_REGEXP, function($matches) use($oStickerModel) {
			static $cache = [];
			if (isset($cache[$matches[0]]))
			{
				return $cache[$matches[0]];
			}

			$output = executeQuery('sticker.getStickerByStickerFileSrl', ['sticker_file_srl' => (int)$matches[2]]);
			if (!$output->toBool() || empty($output->data) || (int)$output->data->sticker_srl !== (int)$matches[1] || $output->data->status === 'STOP')
			{
				return $cache[$matches[0]] = '[스티커]';
			}

			$media = $oStickerModel->_getStickerMedia($output->data);
			// JSON 응답은 코어가 상대 경로를 보정하지 않으므로 ./files/... 형식을 사이트 기준 절대 경로로 바꾼다.
			[$url, $poster] = preg_replace('!^\./!', \RX_BASEURL, [escape($media->url, false), escape($media->poster, false)]);
			$title = escape($output->data->title, false);
			// 알림센터 스킨의 목록 이미지 스타일(float, 45px)이 적용되지 않도록 !important를 사용한다.
			$style = 'display:inline-block !important;float:none !important;width:32px !important;height:32px !important;margin:0 2px !important;border-radius:3px;object-fit:cover;vertical-align:middle';
			return $cache[$matches[0]] = $media->type === 'video'
				? sprintf('<video src="%s" poster="%s" title="%s" aria-label="%s" width="32" height="32" autoplay muted loop playsinline preload="metadata" style="%s"></video>', $url, $poster, $title, $title, $style)
				: sprintf('<img src="%s" alt="%s" title="%s" width="32" height="32" style="%s" />', $url, $title, $title, $style);
		}, $content) ?? $content;
	}
}
