<?php
/**
 * news_admin: deleting news and changing a category's writers need the right to
 *
 * @link https://www.egroupware.org
 * @package news_admin
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\NewsAdmin;

use EGroupware\Api;
use EGroupware\Api\AclFixtureTrait;
use EGroupware\Api\LoggedInTest;

require_once realpath(__DIR__ . '/../../api/tests/LoggedInTest.php');
require_once realpath(__DIR__ . '/../../api/tests/AclFixtureTrait.php');

/**
 * - news_admin_bo::delete() only deletes news from categories the user may write to
 * - save_cat() is authorised by the category's stored writers, not the ones sent along
 * - only admins change a category's writers or create a global category
 *
 * Each test category gets its writers through news_admin's own ACL: the test user, or only
 * another account.
 */
class NewsAclTest extends LoggedInTest
{
	use AclFixtureTrait;

	protected $news_ids = [];
	protected $cat_ids = [];
	protected $had_admin;

	protected function setUp() : void
	{
		$this->had_admin = $GLOBALS['egw_info']['user']['apps']['admin'] ?? null;
		unset($GLOBALS['egw_info']['user']['apps']['admin']);
	}

	protected function tearDown() : void
	{
		if ($this->had_admin !== null) $GLOBALS['egw_info']['user']['apps']['admin'] = $this->had_admin;
		$bo = new \news_admin_bo();
		foreach($this->news_ids as $id)
		{
			$bo->delete(['news_id' => $id], false, true);
		}
		$cats = new Api\Categories('', 'news_admin');
		foreach($this->cat_ids as $cat_id)
		{
			$cats->delete($cat_id, false, true);
		}
		$this->restoreAclFixtures();	// deletes the test accounts
	}

	protected function makeCategory(bool $writable) : int
	{
		$cats = new Api\Categories('', 'news_admin');
		$cat_id = $this->cat_ids[] = $cats->add([
			'name'   => 'NewsAclTest '.bin2hex(random_bytes(3)),
			'parent' => 0,
			'access' => 'public',
		]);
		(new \news_admin_acl())->set_rights($cat_id, [],
			$writable ? [$GLOBALS['egw_info']['user']['account_id']] : [$this->otherAccountId()]);
		return $cat_id;
	}

	protected function makeNews(int $cat_id) : int
	{
		$bo = new \news_admin_bo();
		$bo->init();
		$bo->data = [
			'news_headline' => 'NewsAclTest',
			'news_content'  => 'created by news_admin/tests/NewsAclTest.php',
			'news_date'     => time(),
			'news_begin'    => time(),
			'cat_id'        => $cat_id,
		];
		$this->assertSame(0, $bo->save(null, true), 'could not create the test news');
		return $this->news_ids[] = $bo->data['news_id'];
	}

	protected function newsExists(int $id) : bool
	{
		return (bool)$GLOBALS['egw']->db->select('egw_news', 'news_id', ['news_id' => $id],
			__LINE__, __FILE__, false, '', 'news_admin')->fetchColumn();
	}

	public function testDeleteRefusedWithoutWriteRight()
	{
		$id = $this->makeNews($this->makeCategory(false));
		$this->assertSame(0, (new \news_admin_bo())->delete(['news_id' => $id]));
		$this->assertTrue($this->newsExists($id), 'news of a category the user cannot write to must stay');
	}

	public function testDeleteWithWriteRight()
	{
		$id = $this->makeNews($this->makeCategory(true));
		$this->assertSame(1, (new \news_admin_bo())->delete(['news_id' => $id]));
		$this->assertFalse($this->newsExists($id));
	}

	public function testNonWriterCannotSaveCategoryByClaimingWrite()
	{
		$cat_id = $this->makeCategory(false);
		$bo = new \news_admin_bo();
		$cat = $bo->read_cat($cat_id);
		$cat['cat_writable'] = [$GLOBALS['egw_info']['user']['account_id']];
		$cat['cat_name'] = 'renamed';

		$this->assertFalse($bo->save_cat($cat), 'the stored writers decide, not the ones sent along');
		$this->assertEquals([$this->otherAccountId()], array_values((array)$bo->read_cat($cat_id)['cat_writable']));
	}

	public function testWriterCannotChangeWriters()
	{
		$cat_id = $this->makeCategory(true);
		$bo = new \news_admin_bo();
		$cat = $bo->read_cat($cat_id);
		$cat['cat_writable'] = [$GLOBALS['egw_info']['user']['account_id'], $this->otherAccountId()];

		$this->assertNotEmpty($bo->save_cat($cat), 'a writer may still save the category');
		$this->assertEquals([$GLOBALS['egw_info']['user']['account_id']],
			array_values((array)$bo->read_cat($cat_id)['cat_writable']), 'only admins change the writers');
	}
}
