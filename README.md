# Certify LMS

マルチ資格対応の資格学習プラットフォームです。受講生は資格ごとの教材で学習し、演習問題・模擬試験で理解度を確かめながら、コーチの面談サポートを受けて資格取得を目指せます。

> プロジェクト構造・ドメインモデル・コードの読み進め方は [ONBOARDING.md](./ONBOARDING.md) を参照してください。

## 主な機能

| ロール | 機能 |
|---|---|
| 受講生（student） | 教材閲覧 / 演習問題・苦手分野ドリル / 模擬試験（分野別ヒートマップ・合格可能性スコア）/ 面談予約 / チャット / 学習時間・進捗・ストリーク管理 / 修了証の受領 |
| コーチ（coach） | 教材・演習問題・模試の管理 / 担当受講生の進捗フォロー / 面談対応・面談メモ / チャット |
| 管理者（admin） | ユーザー招待・管理 / 資格・資格分類マスタ管理 / 資格へのコーチ割当 / 面談回数の付与 / 全体ダッシュボード |

## 動作環境

- Docker Desktop / Docker Compose
- 開発環境は Laravel Sail で構築します（PHP コンテナ・MySQL・Mailpit・phpMyAdmin を起動）

### ローカルでの確認環境

2026年12月25日に Windows の WSL（Ubuntu）から Sail を起動し、以下の構成で3ロールのダッシュボード表示を確認しました。

| 項目 | 確認したバージョン |
|---|---|
| PHP CLI / Laravel | 8.5.13 / 10.50.2 |
| MySQL | 8.4 系 |
| Node.js / npm / Vite | 24.24.0 / 12.2.3 / 5.4.21 |
| PHPUnit | 10.5.63 |

初回テストの結果と未確認事項は[初期調査記録](./docs/initial-assessment.md)にまとめています。

## 環境構築手順

以下は新規環境向けの手順です。Windows では Docker Desktop を起動し、WSL の Ubuntu から `docker ps` と `docker compose version` が実行できることを確認してください。既存環境の PHP だけを更新する場合は、手順5の更新手順に進んでください。

### 1. リポジトリの clone

GitHub に SSH 鍵を登録済みの場合の例です。以降の手順はリポジトリのルートで実行します。

```bash
mkdir -p ~/coachtech
cd ~/coachtech
git clone git@github.com:Mussy649/certify-lms.git
cd certify-lms
```

### 2. 環境変数ファイルの作成

```bash
test -f .env || cp .env.example .env
```

`.env.example` は Sail 向けに設定済みのため、コピーするだけでローカル開発を始められます（外部サービス連携のキーは後述）。

### 3. 依存パッケージのインストール（初回のみ）

`vendor/` がまだ無いため、初回のみ Docker 経由で Composer を実行します。ここで使う PHP 8.4 のイメージは依存パッケージの導入用です。アプリの実行には手順5で起動する Sail の PHP 8.5 系を使います。

```bash
docker run --rm \
    -u "$(id -u):$(id -g)" \
    -v "$(pwd):/var/www/html" \
    -w /var/www/html \
    laravelsail/php84-composer:latest \
    composer install --ignore-platform-reqs
```

### 4. Sail エイリアスの設定（推奨）

```bash
alias sail='./vendor/bin/sail'
```

以降のコマンドはこのエイリアス前提で記載します（未設定の場合は `./vendor/bin/sail` に読み替えてください）。

### 5. コンテナの起動

```bash
sail up -d
sail ps
sail php -v
sail artisan --version
```

`laravel.test`、`mysql`、`mailpit`、`phpmyadmin` の起動を確認します。MySQL が `healthy` になってから初期化してください。ポートが競合する場合は、他のプロジェクトで使用中のポートと `.env` の設定を照合します。

#### PHP 8.5.12 から 8.5.13 への更新経緯

2026年12月25日、初回起動時の PHP CLI は 8.5.12 でした。セキュリティ修正の取り込みを目的にアプリ用イメージを再ビルドし、`laravel.test` だけを再作成しました。更新後は PHP 8.5.13、Laravel 10.50.2 を確認しました。

`compose.yaml` は `vendor/laravel/sail/runtimes/8.5` を指定しています。8.5.13 は当日の確認値です。パッチバージョンは固定していないため、再ビルド時の配布状況によって変わります。

既存の開発環境で PHP 8.5 系を更新する手順です。Sail のエイリアスが未設定の場合は手順4を実行してください。

```bash
sail php -v
sail build --pull --no-cache laravel.test
sail up -d --no-deps --force-recreate laravel.test
sail ps
sail php -v
sail artisan --version
```

当日は次のコマンドで配布元の情報も確認し、`php8.5-cli` の導入済み版（Installed）と更新候補（Candidate）がともに `8.5.13-2+ubuntu24.04.1+deb.sury.org+1` であることを確認しました。

```bash
sail root-shell
# 以下はコンテナ内で実行
apt-get update
apt-cache policy php8.5-cli
exit
```

PHP の更新だけなら、アプリキーの再生成や DB の再初期化は不要です。手順8で画面を確認してください。

### 6. アプリケーションの初期化（新規環境のみ）

> **注意**　`migrate:fresh --seed` は接続先の全テーブルを削除して再作成します。次のコマンドで接続先が新規の開発用DB `certify_lms` であることを確認し、残したいデータがある場合は初期化しないでください。

```bash
sail artisan tinker --execute="dump(DB::selectOne('SELECT DATABASE() AS db')->db);"
```

```bash
sail artisan key:generate
sail artisan storage:link
sail artisan migrate:fresh --seed
```

`storage:link` は教材画像・プロフィール画像の配信に必要です。`migrate:fresh --seed` でテーブル作成とデモデータ投入が行われます。

### 7. フロントエンドのビルド

```bash
sail npm install
sail npm run build
```

Blade / CSS / JS を編集しながら開発する場合は、`build` の代わりに `sail npm run dev` を起動したままにしてください（Vite のホットリロードが効きます）。

### 8. 動作確認

http://localhost:8000 にアクセスし、下記の[ログインアカウント](#ログインアカウント)でログインできればセットアップ完了です。

## 開発環境 URL

| 用途 | URL |
|---|---|
| アプリケーション | http://localhost:8000 |
| phpMyAdmin（DB 確認） | http://localhost:8080 |
| Mailpit（メール確認） | http://localhost:8025 |

アプリケーションが送信するメール（招待メールなど）はすべて Mailpit に届きます。実際のメールは送信されません。

## ログインアカウント

`migrate:fresh --seed` 後、以下の固定アカウントが使えます（パスワードはすべて `password`）。

| ロール | メールアドレス | 備考 |
|---|---|---|
| 管理者 | admin@certify-lms.test | 全機能にアクセス可能 |
| コーチ | coach@certify-lms.test | IT 系資格の担当 |
| コーチ | coach2@certify-lms.test | ビジネス系資格の担当 |
| 受講生 | student@certify-lms.test | 受講中の資格・学習履歴・面談などのデモデータ付き |

このほか、ライフサイクル（招待中 / 受講中 / 卒業 / 退会）を網羅したデモユーザーが投入されます。

> 本サービスは**招待制**です。公開の会員登録画面はありません。新規ユーザーを作るには、管理者でログイン → ユーザー管理から招待 → Mailpit で招待メールの URL を開く → オンボーディング登録、という流れになります。

## テスト

`phpunit.xml` は `APP_ENV=testing`、`DB_DATABASE=testing` を指定しています。開発用の `certify_lms` と分けて使用します。初回起動時には MySQL の初期化スクリプトで `testing` を作成します。接続先を確認できない場合は、テスト実行前に設定とDBの存在を確認してください。

```bash
sail artisan test                  # 全テスト実行
sail artisan test --filter=Xxx    # クラス名・メソッド名で絞り込み
```

## コード整形

Laravel Pint を使用しています。コミット前に実行してください。

```bash
sail bin pint --dirty    # 変更ファイルのみ整形
sail bin pint --test     # 整形漏れの確認（CI 相当のチェック）
```

## 使用技術

- PHP 8.5 / Laravel 10
- MySQL 8.4
- Laravel Fortify（認証）/ Laravel Sanctum（API 認証）
- Blade + Tailwind CSS + Vite（JavaScript は素の JS、フレームワーク不使用）
- PHPUnit / Laravel Pint
- league/commonmark（教材本文の Markdown レンダリング）
- Pusher（チャットのリアルタイム配信）
- Docker（Laravel Sail）

## 環境変数

`.env.example` をコピーするだけで、すべての機能がローカルで動作します（メールは Mailpit に配信されます）。

- `PUSHER_*` — チャットのリアルタイム配信に使用します。有効にする場合は Pusher のキーを取得して設定し、`BROADCAST_DRIVER=pusher` に変更してください。未設定（既定の `BROADCAST_DRIVER=log`）でもメッセージの送受信自体は動作し、相手画面へのリアルタイム反映のみ行われません

新しい環境変数やセットアップ手順を追加した場合は、`.env.example` と本 README に追記し、チームの誰でも環境を再現できる状態を保ってください。
