<?php
declare(strict_types=1);

use app\dao\content\message\MessageDao;
use app\enum\system\MessageStatus;
use app\service\admin\content\message\NotifyService;
use app\service\admin\content\message\SubscribeService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;

/**
 * 消息通知对象级授权回归用例（CWE-639 / CWE-862）
 *
 * 任何按 id 的读取、标记已读、删除操作都必须限定 receiver_id，
 * 不能让已登录管理员通过枚举 id 访问或篡改他人消息。
 */
final class NotifyOwnerScopeTest extends TestCase
{
    private const OWN_ID       = 'own-unread';
    private const OWN_READ_ID  = 'own-read';
    private const OTHER_ID     = 'other-unread';
    private const OWNER        = '1';
    private const OTHER_OWNER  = '2';

    private Capsule $capsule;
    private NotifyService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        $schema = $this->capsule->schema();
        $schema->create('sys_message', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('definition_id')->nullable();
            $table->string('category_id')->nullable();
            $table->string('title')->nullable();
            $table->text('content')->nullable();
            $table->string('sender_id')->nullable();
            $table->string('receiver_id')->index();
            $table->string('status')->default(MessageStatus::UNREAD->value);
            $table->integer('priority')->default(0);
            $table->string('channel')->nullable();
            $table->string('related_id')->nullable();
            $table->string('related_type')->nullable();
            $table->string('action_url')->nullable();
            $table->text('action_params')->nullable();
            $table->text('extra_data')->nullable();
            $table->string('message_uuid')->nullable();
            $table->integer('read_at')->nullable();
            $table->integer('expired_at')->nullable();
            $table->integer('created_at')->nullable();
            $table->integer('updated_at')->nullable();
        });

        $schema->create('sys_admin', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('real_name')->nullable();
            $table->string('user_name')->nullable();
            $table->string('dept_id')->nullable();
            $table->integer('deleted_at')->nullable();
            $table->integer('created_at')->nullable();
            $table->integer('updated_at')->nullable();
        });

        $this->capsule->table('sys_admin')->insert([
            'id'        => 'sender',
            'real_name' => '发送人',
            'user_name' => 'sender',
        ]);

        $this->seedMessages();

        $this->service = new NotifyService(
            $this->createMock(MessageDao::class),
            $this->createMock(SubscribeService::class)
        );
    }

    protected function tearDown(): void
    {
        $this->capsule->getDatabaseManager()->purge('default');
        parent::tearDown();
    }

    private function seedMessages(): void
    {
        $this->capsule->table('sys_message')->insert([
            [
                'id'          => self::OWN_ID,
                'receiver_id' => self::OWNER,
                'sender_id'   => 'sender',
                'title'       => '自己的未读消息',
                'content'     => 'own secret',
                'status'      => MessageStatus::UNREAD->value,
            ],
            [
                'id'          => self::OWN_READ_ID,
                'receiver_id' => self::OWNER,
                'sender_id'   => 'sender',
                'title'       => '自己的已读消息',
                'content'     => 'own read',
                'status'      => MessageStatus::READ->value,
            ],
            [
                'id'          => self::OTHER_ID,
                'receiver_id' => self::OTHER_OWNER,
                'sender_id'   => 'sender',
                'title'       => '他人的未读消息',
                'content'     => 'other secret',
                'status'      => MessageStatus::UNREAD->value,
            ],
        ]);
    }

    private function message(string $id): ?object
    {
        return $this->capsule->table('sys_message')->where('id', $id)->first();
    }

    public function testGetDetailCannotReadOtherUsersMessage(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $this->service->getDetail(self::OTHER_ID, self::OWNER);
    }

    public function testGetDetailReturnsOwnMessage(): void
    {
        $detail = $this->service->getDetail(self::OWN_ID, self::OWNER);

        self::assertSame(self::OWN_ID, $detail['id']);
        self::assertSame('own secret', $detail['content']);
    }

    public function testMarkReadCannotMutateOtherUsersMessage(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $this->service->markRead(self::OTHER_ID, self::OWNER);
    }

    public function testMarkReadOnlyMutatesOwnMessage(): void
    {
        self::assertTrue($this->service->markRead(self::OWN_ID, self::OWNER));
        self::assertSame(MessageStatus::READ->value, $this->message(self::OWN_ID)->status);
        self::assertSame(MessageStatus::UNREAD->value, $this->message(self::OTHER_ID)->status);
    }

    public function testBatchMarkReadOnlyMutatesOwnMessages(): void
    {
        $affected = $this->service->batchMarkRead([self::OWN_ID, self::OTHER_ID], self::OWNER);

        self::assertSame(1, $affected);
        self::assertSame(MessageStatus::READ->value, $this->message(self::OWN_ID)->status);
        self::assertSame(MessageStatus::UNREAD->value, $this->message(self::OTHER_ID)->status);
    }

    public function testDeleteCannotRemoveOtherUsersMessage(): void
    {
        $deleted = $this->service->delete(self::OTHER_ID, self::OWNER);

        self::assertSame(0, $deleted);
        self::assertNotNull($this->message(self::OTHER_ID));
    }

    public function testDeleteOnlyRemovesOwnMessage(): void
    {
        $deleted = $this->service->delete(self::OWN_ID, self::OWNER);

        self::assertSame(1, $deleted);
        self::assertNull($this->message(self::OWN_ID));
        self::assertNotNull($this->message(self::OTHER_ID));
    }

    public function testBatchDeleteOnlyRemovesOwnMessages(): void
    {
        $deleted = $this->service->batchDelete([self::OWN_ID, self::OTHER_ID], self::OWNER);

        self::assertSame(1, $deleted);
        self::assertNull($this->message(self::OWN_ID));
        self::assertNotNull($this->message(self::OTHER_ID));
    }

    public function testMarkAllReadAndUnreadCountStayOwnerScoped(): void
    {
        self::assertSame(1, $this->service->getUnreadCount(self::OWNER)['total']);
        self::assertSame(1, $this->service->getUnreadCount(self::OTHER_OWNER)['total']);

        self::assertSame(1, $this->service->markAllRead(self::OWNER));

        self::assertSame(0, $this->service->getUnreadCount(self::OWNER)['total']);
        self::assertSame(1, $this->service->getUnreadCount(self::OTHER_OWNER)['total']);
    }

    public function testControllerPassesCurrentUserToEveryByIdAction(): void
    {
        $source = (string)file_get_contents(
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'app/adminapi/controller/content/message/NotifyController.php'
        );

        foreach ([
            'getDetail($id, $uid)',
            'markRead($id, $uid)',
            'batchMarkRead($ids, $uid)',
            'delete($id, $uid)',
            'batchDelete($ids, $uid)',
        ] as $call) {
            self::assertStringContainsString($call, $source);
        }

        foreach ([
            'getDetail($id)',
            'markRead($id)',
            'batchMarkRead($ids)',
            'delete($id)',
            'batchDelete($ids)',
        ] as $unsafeCall) {
            self::assertStringNotContainsString($unsafeCall, $source);
        }
    }

    public function testServiceRoutesByIdActionsThroughOwnerScopedQuery(): void
    {
        $source = (string)file_get_contents(
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'app/service/admin/content/message/NotifyService.php'
        );

        self::assertStringContainsString("private function ownedQuery(string \$userId)", $source);
        self::assertStringContainsString('Message::ownedBy($userId)', $source);
        self::assertStringNotContainsString('Message::destroy($id)', $source);
        self::assertStringNotContainsString('Message::destroy($ids)', $source);

        $modelSource = (string)file_get_contents(
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'app/model/content/message/Message.php'
        );
        self::assertStringContainsString('function scopeOwnedBy(', $modelSource);
        self::assertStringContainsString("return \$query->where('receiver_id', \$userId);", $modelSource);
    }
}
