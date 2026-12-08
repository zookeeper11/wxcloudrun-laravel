<?php

use Illuminate\Http\Request;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
| 路由自动带 /api 前缀（见 app/Providers/RouteServiceProvider.php）。
| 模板原生的 /api/count 保留；「去动物园散步才是正经事」的同步接口在下方。
*/

// ---------- 模板原生计数器（保留，便于验证部署是否成功）----------
Route::get('/count', 'CounterController@getCount');
Route::post('/count', 'CounterController@updateCount');

// ---------- 去动物园散步才是正经事 · 数据同步 API ----------
Route::get('/health', 'ZooWalkController@health');
Route::post('/admin/login', 'ZooWalkController@adminLogin');
Route::get('/bootstrap', 'ZooWalkController@bootstrap');
Route::put('/catalog', 'ZooWalkController@putCatalog');
Route::put('/draft', 'ZooWalkController@putDraft');
Route::put('/plans', 'ZooWalkController@putPlans');
Route::put('/ratings', 'ZooWalkController@putRatings');
Route::put('/places', 'ZooWalkController@putPlaces');
Route::put('/routines', 'ZooWalkController@putRoutines');
Route::get('/debug/headers', 'ZooWalkController@debugHeaders');

// ---------- 天阙山 · 问鼎录 · 天梯榜 ----------
Route::get('/rank', 'GameController@index');
Route::post('/rank', 'GameController@report');

// ---------- 账号 / 传音筒 / 日程响应 API ----------
Route::post('/user/register', 'SocialController@register');
Route::get('/user/profile', 'SocialController@profile');
Route::get('/user/search', 'SocialController@searchUser');
Route::get('/groups', 'SocialController@listGroups');
Route::post('/groups', 'SocialController@createGroup');
Route::get('/groups/{id}/members', 'SocialController@listMembers');
Route::post('/groups/{id}/members', 'SocialController@addMember');
Route::delete('/groups/{id}/members/{memberId}', 'SocialController@removeMember');
Route::post('/pushes', 'SocialController@createPush');
Route::get('/pushes', 'SocialController@listPushes');
Route::get('/pushes/{id}', 'SocialController@getPush');
Route::post('/pushes/{id}/response', 'SocialController@respond');
