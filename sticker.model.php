<?php
/*! Copyright (C) 2016 BGM STORAGE. All rights reserved. */
/**
 * @class  stickerModel
 * @author Huhani (mmia268@gmail.com)
 * @brief  Sticker module model class.
 */

class stickerModel extends sticker
{
	function init()
	{
	}

	function getConfig()
	{
		static $config = null;
		if(is_null($config))
		{
			$oModuleModel = ModuleModel::getInstance();
			$config = $oModuleModel->getModuleConfig('sticker');
			if(!$config)
			{
				$config = new stdClass;
			}

			unset($config->body);
			unset($config->_filter);
			unset($config->error_return_url);
			unset($config->act);
			unset($config->module);
		}

		return $config;
	}

	function getCommentStickerList(){
		$logged_info =  Context::get('logged_info');
		$sticker_array = $this->getDefaultSticker();

		$defaultStickerCount = count($sticker_array);
		$page = Context::get('page') ? Context::get('page') : 1;
		$date = date('YmdHis');

		$list_count = Rhymix\Framework\UA::isMobile() ? 5 : 12;

		if($logged_info){
			$args = new stdClass();
			$args->page = $page;
			$args->list_count = $page == 1 ? ($list_count-$defaultStickerCount) : $list_count;
			$args->page_count = 2;
			$args->order_type = 'asc';
			$args->member_srl = $logged_info->member_srl;
			$args->date = $date;
			$output2 = executeQueryArray('sticker.getStickerMylist', $args);

			$count = $page > 1 || $defaultStickerCount == 5 ? $defaultStickerCount : 0;

			if($page > 1){
				unset($sticker_array);
				$sticker_array = array();
				$prev_page = new stdClass();
				$prev_page->page = $page-1;
				$prev_page->list_count = $list_count;
				$prev_page->order_type = 'asc';
				$prev_page->member_srl = $logged_info->member_srl;
				$prev_page->date = $date;
				$output = executeQueryArray('sticker.getStickerMylist', $prev_page);
				$prev_data = $output->data;
				$prev_page_count = count($output->data);

				if($prev_page_count > $list_count-$defaultStickerCount){
					end($prev_data);
					$countMovePos = $defaultStickerCount && $defaultStickerCount - ($list_count - $prev_page_count) > 0 ? $defaultStickerCount - ($list_count - $prev_page_count) : $defaultStickerCount;
					for($i=1; $i<$countMovePos; $i++){
						prev($prev_data);
					}
					for($i=$countMovePos; $i>0; $i--){
						$current = current($prev_data);

						$args = new stdClass();
						$args->sticker_srl = $current->sticker_srl;
						$args->no = 0;
						$output1 = executeQueryArray('sticker.getStickerMainImage', $args);

						$obj = new stdClass();
						$obj->sticker_srl = $current->sticker_srl;
						$obj->title = $current->title;
						$obj->main_image = isset($output1->data[0]->url) ? $output1->data[0]->url : '';

						if($i !== 1){
							next($prev_data);
						}
						array_push($sticker_array, $obj);
						$count++;
					}
				}
			}


			foreach($output2->data as $key=>$sticker){
				if($count >= $list_count){
					break;
				}
				$args1 = new stdClass();
				$args1->sticker_srl = $sticker->sticker_srl;
				$args1->no = 0;
				$output1 = executeQueryArray('sticker.getStickerMainImage', $args1);
			
				$obj = new stdClass();
				$obj->sticker_srl = $sticker->sticker_srl;
				$obj->title = $sticker->title;
				$obj->main_image = isset($output1->data[0]->url) ? $output1->data[0]->url : '';
				array_push($sticker_array, $obj);
				$count++;
			}

			//$this->add("page_navigation", $output2->page_navigation);

		}

		$this->add("sticker", $sticker_array);

	}

	function getStickerPickerList(){
		$logged_info = Context::get('logged_info');
		$member_srl = $logged_info ? $logged_info->member_srl : 0;
		$config = $this->getConfig();
		$sticker_array = array();
		$seen = array();

		foreach(explode(',', $config->default_sticker ?? '') as $sticker_srl){
			$sticker_srl = trim($sticker_srl);
			if(!$sticker_srl || isset($seen[$sticker_srl])) continue;
			$pack = $this->_getPickerPack($sticker_srl);
			if($pack){
				$sticker_array[] = $pack;
				$seen[$sticker_srl] = true;
			}
		}

		if($member_srl){
			$args = new stdClass();
			$args->page = 1;
			$args->list_count = 10000;
			$args->page_count = 1;
			$args->order_type = 'asc';
			$args->member_srl = $member_srl;
			$args->date = date('YmdHis');
			$output = executeQueryArray('sticker.getStickerMylist', $args);
			if(!$output->toBool()) return $output;
			foreach((array)$output->data as $sticker){
				if(isset($seen[$sticker->sticker_srl])) continue;
				$pack = $this->_getPickerPack($sticker->sticker_srl);
				if($pack){
					$sticker_array[] = $pack;
					$seen[$sticker->sticker_srl] = true;
				}
			}
		}

		$this->add('sticker', $sticker_array);
	}

	function getStickerElemList(){
		$sticker_srl = Context::get('sticker_srl');
		$logged_info = Context::get('logged_info');
		$member_srl = $logged_info ? $logged_info->member_srl : 0;

		if(!$sticker_srl){
			return $this->createObject(-1,'invalid_sticker');
		}

		$isDefaultSticker = $this->checkDefaultSticker($sticker_srl);
		if(!$isDefaultSticker){
			if(!$member_srl){
				return $this->createObject(-1,'invalid_sticker');
			}

			$isAccessable = $this->checkBuySticker($member_srl, $sticker_srl);
			if(!$isAccessable){
				return $this->createObject(-1,'invalid_sticker');
			}
		}

		$stickerImageArray = array();

		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$output = executeQueryArray('sticker.getStickerImage', $args);
		if(empty($output->data)){
			return $this->createObject(-1,'invalid_sticker');
		}
		foreach($output->data as $value){
			array_push($stickerImageArray, $this->_getStickerMedia($value));
		}

		$this->add("stickerImage", $stickerImageArray);

	}

	function resolveStickers(){
		$logged_info = Context::get('logged_info');
		$member_srl = $logged_info ? $logged_info->member_srl : 0;
		$requested = json_decode((string)Context::get('stickers'), true);
		if(!is_array($requested)) return $this->createObject(-1, 'invalid_sticker');

		$resolved = array();
		$seen = array();
		foreach(array_slice($requested, 0, 200) as $item){
			$sticker_srl = (int)($item['sticker_srl'] ?? 0);
			$sticker_file_srl = (int)($item['sticker_file_srl'] ?? 0);
			$key = $sticker_srl . '|' . $sticker_file_srl;
			if(!$sticker_srl || !$sticker_file_srl || isset($seen[$key])) continue;
			$seen[$key] = true;
			$obj = new stdClass();
			$obj->sticker_srl = $sticker_srl;
			$obj->sticker_file_srl = $sticker_file_srl;
			$obj->valid = false;
			if(!$this->_canUseSticker($member_srl, $sticker_srl, $logged_info)){
				$resolved[] = $obj;
				continue;
			}
			$args = new stdClass();
			$args->sticker_file_srl = $sticker_file_srl;
			$output = executeQuery('sticker.getStickerByStickerFileSrl', $args);
			if(!$output->toBool() || empty($output->data) || (int)$output->data->sticker_srl !== $sticker_srl || $output->data->status === 'STOP'){
				$resolved[] = $obj;
				continue;
			}
			$media = $this->_getStickerMedia($output->data);
			$obj->valid = true;
			$obj->title = $output->data->title;
			$obj->name = $media->name;
			$obj->type = $media->type;
			$obj->url = $media->url;
			$obj->poster = $media->poster;
			$resolved[] = $obj;
		}

		$this->add('stickers', $resolved);
	}

	/**
	 * 스티커 코드에 해당하는 표시 정보를 JSON으로 반환한다. (서드파티 연동용)
	 *
	 * 이미 작성된 스티커를 보여주기 위한 기능이므로 구매 여부는 검사하지 않는다.
	 * 작성 시 사용 권한은 resolveStickers로 확인한다.
	 */
	function getStickerMediaList(){
		$codes = Context::get('stickers');
		if(!is_string($codes) || !preg_match_all('/[0-9]+\|[0-9]+/', $codes, $matches)){
			return $this->createObject(-1, 'invalid_sticker');
		}
		if(count(array_unique($matches[0])) > 200){
			return $this->createObject(-1, 'msg_invalid_request');
		}

		$this->add('stickers', array_values($this->getStickerMediaByCodes($matches[0])));
	}

	/**
	 * 스티커 코드에 해당하는 표시 정보를 쿼리 한 번으로 불러온다.
	 *
	 * 같은 요청에서 이미 불러온 스티커는 다시 조회하지 않는다.
	 *
	 * @param string|array $codes "30146|30153", "{@sticker:30146|30153}", 코드가 포함된 본문 또는 그 배열
	 * @return array "스티커번호|파일번호"를 키로 하는 배열. 삭제되거나 정지된 스티커는 valid가 false이다.
	 */
	function getStickerMediaByCodes($codes){
		static $cache = array();

		preg_match_all('/([0-9]+)\|([0-9]+)/', implode(',', (array)$codes), $matches, PREG_SET_ORDER);
		$result = array();
		$file_srls = array();
		foreach($matches as $match){
			$code = (int)$match[1] . '|' . (int)$match[2];
			$result[$code] = $cache[$code] ?? null;
			if(!$result[$code]) $file_srls[$code] = (int)$match[2];
		}
		if(!$file_srls) return $result;

		$output = executeQueryArray('sticker.getStickersByStickerFileSrls', ['sticker_file_srls' => array_values(array_unique($file_srls))]);
		if(!$output->toBool()){
			throw new Rhymix\Framework\Exceptions\QueryError($output->getMessage());
		}
		$rows = array_column($output->data, null, 'sticker_file_srl');

		foreach($file_srls as $code => $sticker_file_srl){
			$obj = new stdClass();
			$obj->code = $code;
			$obj->sticker_srl = (int)$code;
			$obj->sticker_file_srl = $sticker_file_srl;
			$row = $rows[$sticker_file_srl] ?? null;
			$obj->valid = $row && (int)$row->sticker_srl === $obj->sticker_srl && $row->status !== 'STOP';
			if($obj->valid){
				$media = $this->_getStickerMedia($row);
				$obj->title = $row->title;
				$obj->type = $media->type;
				// JSON 응답이나 하위 경로에서도 쓸 수 있도록 ./files/... 형식을 사이트 기준 절대 경로로 바꾼다.
				$obj->url = preg_replace('!^\./!', \RX_BASEURL, $media->url);
				$obj->poster = preg_replace('!^\./!', \RX_BASEURL, $media->poster);
				$obj->link = getNotEncodedUrl('', 'mid', 'sticker', 'sticker_srl', $obj->sticker_srl);
			}
			$result[$code] = $cache[$code] = $obj;
		}

		return $result;
	}

	/**
	 * HTML에 포함된 모든 {@sticker:스티커번호|파일번호} 코드를 스티커 이미지 또는 동영상으로 치환한다.
	 *
	 * 코드 외의 내용은 그대로 반환하므로, 일반 텍스트는 먼저 escape()한 뒤 넘겨야 한다.
	 *
	 * @param string $content
	 * @param int $size 가로, 세로 크기(px)
	 * @return string
	 */
	function replaceStickerCodes($content, $size = 140){
		$content = (string)$content;
		$regexp = '/{@sticker:([0-9]+)\|([0-9]+)}/i';
		if(!preg_match_all($regexp, $content, $matches)) return $content;

		$stickers = $this->getStickerMediaByCodes($matches[0]);
		return preg_replace_callback($regexp, function($match) use($stickers, $size){
			$sticker = $stickers[(int)$match[1] . '|' . (int)$match[2]];
			if(!$sticker->valid) return $this->getConfig()->deleted_sticker ?? '';

			$title = escape($sticker->title, false);
			$link = escape($sticker->link, false);
			if(!empty($_COOKIE['txtmode'])) return sprintf('<a href="%s">(%s)</a>', $link, $title);

			$style = 'width:100%;height:100%;object-fit:cover;display:block';
			$media = $sticker->type === 'video'
				? sprintf('<video src="%s" poster="%s" aria-label="%s" autoplay muted loop playsinline preload="metadata" style="%s"></video>', escape($sticker->url, false), escape($sticker->poster, false), $title, $style)
				: sprintf('<img src="%s" alt="%s" style="%s" />', escape($sticker->url, false), $title, $style);
			return sprintf('<a href="%s" title="%s" style="display:inline-block;width:%dpx;height:%dpx;border-radius:3px;overflow:hidden;vertical-align:middle">%s</a>', $link, $title, $size, $size, $media);
		}, $content);
	}

	function _getPickerPack($sticker_srl){
		$sticker = $this->getSticker($sticker_srl);
		if(!$sticker || $sticker->status === 'STOP') return false;
		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$args->no = 0;
		$output = executeQueryArray('sticker.getStickerMainImage', $args);
		if(!$output->toBool() || empty($output->data[0])) return false;
		$media = $this->_getStickerMedia($output->data[0]);
		$obj = new stdClass();
		$obj->sticker_srl = $sticker->sticker_srl;
		$obj->title = $sticker->title;
		$obj->main_image = $media->poster;
		$obj->type = $media->type;
		$obj->url = $media->url;
		$obj->poster = $media->poster;
		return $obj;
	}

	function _getStickerMedia($value){
		$obj = new stdClass();
		$obj->sticker_srl = $value->sticker_srl ?? null;
		$obj->sticker_file_srl = $value->sticker_file_srl;
		$name = pathinfo((string)$value->file_name, PATHINFO_FILENAME);
		$obj->name = htmlspecialchars($name, ENT_QUOTES, 'UTF-8', false);
		$obj->type = str_ends_with(strtolower((string)$value->url), '.mp4') ? 'video' : 'image';
		$obj->url = $value->url;
		$obj->poster = $obj->type === 'video' ? substr($value->url, 0, -4) . '.webp' : $value->url;
		return $obj;
	}

	function _canUseSticker($member_srl, $sticker_srl, $logged_info = null){
		if($logged_info && ($logged_info->is_admin ?? 'N') === 'Y') return true;
		return $this->checkDefaultSticker($sticker_srl) || ($member_srl && $this->checkBuySticker($member_srl, $sticker_srl));
	}

	function getCommentSticekrCountByDocumentSrl($document_srl = 0, $member_srl = 0){
		$args = new stdClass();
		$args->document_srl = $document_srl;
		$args->member_srl = $member_srl;
		$args->content = "{@sticker:";
		$output = executeQuery('sticker.getCommentStickerByMemberSrl', $args);
		if(!$output->toBool()){
			return false;
		}
		$comments = $output->data;
		$typeComment = gettype($comments);
		$count = 0;

		if($typeComment === 'object'){
			if(preg_match('/{@sticker:[0-9]+\|[0-9]+}/i', $comments->content)){
				$count++;
			}
		} else {
			foreach($comments as $value){
				if(preg_match('/{@sticker:[0-9]+\|[0-9]+}/i', $value->content)){
					$count++;
				}
			}
		}

		return $count;
	}

	function getSticker($sticker_srl){
		if(!$sticker_srl){
			return false;
		}

		$args = new stdClass();
		$args->sticker_srl = $sticker_srl;
		$output = executeQuery('sticker.getSticker', $args);
		return !empty($output->data) ? $output->data : false;
	}

	function getDefaultSticker(){
		$config = $this->getConfig();
		$defaultSticker = isset($config->default_sticker) ? $config->default_sticker : '';
		$sticker = explode(',', $defaultSticker);
		$stickerArray = array();
		foreach($sticker as $key=>$value){
			$value = trim($value);
			$oSticker = $this->getSticker($value);

			if($key < 5 && $oSticker && $oSticker->status != "STOP"){
				$args = new stdClass();
				$args->sticker_srl = $value;
				$args->no = 0;
				$output = executeQueryArray('sticker.getStickerMainImage', $args);

				$obj = new stdClass();
				$obj->sticker_srl = $oSticker->sticker_srl;
				$obj->title = $oSticker->title;
				$obj->main_image = isset($output->data[0]->url) ? $output->data[0]->url : '';

				array_push($stickerArray, $obj);
			}
		}

		return $stickerArray;
	}

	function checkDefaultSticker($sticker_srl){
		$config = $this->getConfig();
		$defaultSticker = isset($config->default_sticker) ? $config->default_sticker : '';
		$sticker = explode(',', $defaultSticker);
		foreach($sticker as $value){
			$value = trim($value);
			if($value == $sticker_srl){
				return true;
				break;
			}
		}

		return false;
	}

	function checkBuySticker($member_srl = 0, $sticker_srl = 0){
		$args = new stdClass();
		$args->member_srl = $member_srl;
		$args->sticker_srl = $sticker_srl;
		$args->date = date("YmdHis");
		$output = executeQuery('sticker.getStickerBuyCheck', $args);
		return (!$output->toBool() || $output->data->count == 0) ? FALSE : TRUE;
	}

}

/* End of file sticker.model.php */
/* Location: ./modules/sticker/sticker.model.php */
