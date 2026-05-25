<?php

namespace Firevel\Includes\Tests;

use Firevel\Includes\ServiceProvider;
use Firevel\Includes\Tests\Models\Post;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('posts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('title')->nullable();
            $table->nullableMorphs('subject');
            $table->timestamps();
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('post_id');
            $table->string('body')->nullable();
            $table->string('status')->nullable();
            $table->boolean('visible')->default(true);
            $table->timestamps();
        });

        Schema::create('replies', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('comment_id');
            $table->string('body')->nullable();
            $table->timestamps();
        });
    }

    protected function getPackageProviders($app)
    {
        return [ServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    /**
     * One post with a published+visible comment and a draft+hidden comment,
     * each carrying a reply.
     */
    protected function seedData(): void
    {
        $post = Post::create(['title' => 'First post']);

        $published = $post->comments()->create([
            'body' => 'Published', 'status' => 'published', 'visible' => true,
        ]);
        $published->replies()->create(['body' => 'Reply to published']);

        $draft = $post->comments()->create([
            'body' => 'Draft', 'status' => 'draft', 'visible' => false,
        ]);
        $draft->replies()->create(['body' => 'Reply to draft']);
    }
}
