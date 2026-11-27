<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 博客收到新评论时，通过 Qmsg酱 把评论完整内容推送到你的 QQ
 *
 * @package Qmsg 评论推送
 * @author dieyi
 * @link https://qmsg.zendee.cn
 * @since 1.1
 * @version 1.0.0
 */
class Qmsg_Plugin implements Typecho_Plugin_Interface
{
    /** Qmsg 接口地址 */
    const API_BASE = 'https://qmsg.zendee.cn';

    /**
     * 激活插件
     *
     * @access public
     * @static
     * @return string
     * @throws Typecho_Plugin_Exception
     */
    public static function activate()
    {
        // 前台提交评论完成
        Typecho_Plugin::factory('Widget_Feedback')->finishComment = array('Qmsg_Plugin', 'onFinishComment');

        // 后台回复评论完成
        Typecho_Plugin::factory('Widget_Comments_Edit')->finishComment = array('Qmsg_Plugin', 'onFinishComment');

        return _t('插件已启用，请到插件设置里填写 Qmsg Key');
    }

    /**
     * 禁用插件
     *
     * @access public
     * @static
     * @return string
     */
    public static function deactivate()
    {
        return _t('Qmsg 评论推送已禁用');
    }

    /**
     * 插件配置表单
     *
     * @access public
     * @static
     * @param Typecho_Widget_Helper_Form $form 配置表单
     * @return void
     */
    public static function config(Typecho_Widget_Helper_Form $form)
    {
        $key = new Typecho_Widget_Helper_Form_Element_Text(
            'key',
            null,
            '',
            _t('Qmsg Key'),
            _t('在 <a href="https://qmsg.zendee.cn/user" target="_blank">qmsg.zendee.cn 控制台</a>获取 API Key。'
                . 'QQ 扫码添加机器人为好友后，把 Key 发给机器人完成绑定。')
        );
        $form->addInput($key);

        $group = new Typecho_Widget_Helper_Form_Element_Text(
            'group',
            null,
            '',
            _t('QQ 群号（可选）'),
            _t('留空则推送到机器人私聊；填写后推送到指定 QQ 群（需先在 Qmsg 控制台完成群绑定）。')
        );
        $form->addInput($group);

        $pushAdminReply = new Typecho_Widget_Helper_Form_Element_Radio(
            'pushAdminReply',
            array('1' => _t('推送'), '0' => _t('不推送')),
            '0',
            _t('博主在后台回复评论时'),
            _t('默认不推送博主自己从后台发出的回复，避免打扰。')
        );
        $form->addInput($pushAdminReply);

        $showMail = new Typecho_Widget_Helper_Form_Element_Radio(
            'showMail',
            array('1' => _t('显示'), '0' => _t('不显示')),
            '1',
            _t('消息中显示评论者邮箱'),
            _t('便于识别评论者身份。')
        );
        $form->addInput($showMail);
    }

    /**
     * 个人用户配置表单（本插件不使用）
     *
     * @access public
     * @static
     * @param Typecho_Widget_Helper_Form $form 配置表单
     * @return void
     */
    public static function personalConfig(Typecho_Widget_Helper_Form $form)
    {
    }

    /**
     * 评论完成后的回调
     *
     * @access public
     * @static
     * @param Widget_Abstract_Comments $comment 评论组件
     * @return void
     */
    public static function onFinishComment($comment)
    {
        try {
            $options = Helper::options()->plugin('Qmsg');

            if ('' === trim((string)$options->key)) {
                return;
            }

            // 后台回复：按配置决定是否推送
            $class = get_class($comment);
            $fromAdmin = (false !== strpos($class, 'Comments_Edit')
                || false !== strpos($class, 'Comments\\Edit'));
            if ($fromAdmin && '1' !== (string)$options->pushAdminReply) {
                return;
            }

            $statusMap = array(
                'approved' => '已通过',
                'waiting' => '待审核',
                'spam'     => '垃圾',
            );
            $status = (string)$comment->status;

            $db = Typecho_Db::get();

            // 评论所属文章标题
            $post = $db->fetchRow($db->select('title')
                ->from('table.contents')->where('cid = ?', $comment->cid)->limit(1));

            // 若为回复，取被回复者昵称
            $parentAuthor = null;
            if (!empty($comment->parent)) {
                $parent = $db->fetchRow($db->select('author')
                    ->from('table.comments')->where('coid = ?', (int)$comment->parent)->limit(1));
                if ($parent) {
                    $parentAuthor = $parent['author'];
                }
            }

            // 拼装消息
            $lines = array('博客收到新评论');

            if (null !== $parentAuthor) {
                $lines[] = '回复对象：@' . $parentAuthor;
            }

            $lines[] = '昵称：' . (string)$comment->author;

            if ('1' === (string)$options->showMail && !empty($comment->mail)) {
                $lines[] = '邮箱：' . (string)$comment->mail;
            }

            if ($post) {
                $lines[] = '文章：《' . $post['title'] . '》';
            }

            $lines[] = '状态：' . (isset($statusMap[$status]) ? $statusMap[$status] : $status);
            $lines[] = '内容：' . (string)$comment->text;

            // 定位到该条评论的链接（锚点 #comment-{coid}，开启评论分页时自动计算页码）
            try {
                $link = (string)$comment->permalink;
            } catch (\Exception $e) {
                $link = '';
            }

            if ('' !== $link) {
                $lines[] = '';
                $lines[] = '查看：' . $link;
            }

            // 后台评论管理入口，方便直接点击进入
            $siteOptions = Helper::options();
            $adminLink = Typecho_Common::url('manage-comments.php', $siteOptions->adminUrl);
            if (0 !== strpos($adminLink, 'http')) {
                $adminLink = rtrim((string)$siteOptions->siteUrl, '/') . $adminLink;
            }
            $lines[] = '管理：' . $adminLink;

            $msg = implode("\n", $lines);

            // Qmsg 消息最长 1800 字符
            if (function_exists('mb_strlen') && mb_strlen($msg, 'UTF-8') > 1750) {
                $msg = mb_substr($msg, 0, 1750, 'UTF-8') . "\n…";
            } elseif (!function_exists('mb_strlen') && strlen($msg) > 3500) {
                $msg = substr($msg, 0, 3500) . "\n…";
            }

            // 异步推送：先让访客拿到评论响应，HTTP 调用放到请求收尾阶段执行
            register_shutdown_function(array('Qmsg_Plugin', 'asyncPush'), $msg);
        } catch (\Exception $e) {
            // 推送失败不影响正常评论流程
            error_log('[Qmsg] ' . $e->getMessage());
        }
    }

    /**
     * 请求收尾阶段执行推送：访客已收到响应，HTTP 慢或失败都不影响评论体验
     *
     * @access public
     * @static
     * @param string $msg 消息内容
     * @return void
     */
    public static function asyncPush($msg)
    {
        // 给收尾阶段单独的时间额度
        @set_time_limit(60);

        // 释放会话锁，避免阻塞同一访客的下一个请求
        if (function_exists('session_write_close')) {
            @session_write_close();
        }

        // 把响应立刻刷给访客（PHP-FPM 环境；其他环境自动退化为同步推送）
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }

        try {
            self::push($msg);
        } catch (\Exception $e) {
            error_log('[Qmsg] ' . $e->getMessage());
        }
    }

    /**
     * 调用 Qmsg 接口推送消息
     *
     * @access private
     * @static
     * @param string $msg 消息内容
     * @return bool
     */
    private static function push($msg)
    {
        $options = Helper::options()->plugin('Qmsg');
        $key = trim((string)$options->key);

        if ('' === $key) {
            return false;
        }

        $data = array('msg' => $msg);
        $group = trim((string)$options->group);
        if ('' !== $group) {
            $data['group'] = $group;
        }

        $response = self::httpPost(self::API_BASE . '/v3/send/' . rawurlencode($key), $data);

        if (null === $response) {
            return false;
        }

        $json = json_decode($response, true);
        if (!is_array($json) || empty($json['success'])) {
            error_log('[Qmsg] 推送失败: ' . substr((string)$response, 0, 200));
            return false;
        }

        return true;
    }

    /**
     * 发起 POST 请求（优先 curl，回退 file_get_contents）
     *
     * @access private
     * @static
     * @param string $url 请求地址
     * @param array $data 表单数据
     * @return string|null
     */
    private static function httpPost($url, array $data)
    {
        $body = http_build_query($data);

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT        => 5,
            ));
            $response = curl_exec($ch);

            if (false === $response) {
                error_log('[Qmsg] curl 错误: ' . curl_error($ch));
                curl_close($ch);
                return null;
            }

            curl_close($ch);
            return $response;
        }

        $context = stream_context_create(array(
            'http' => array(
                'method'  => 'POST',
                'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $body,
                'timeout' => 5,
            ),
        ));

        $response = @file_get_contents($url, false, $context);

        return false === $response ? null : $response;
    }
}

