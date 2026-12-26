# Certify LMS

> [!NOTE]
> **READMEの更新箇所について**
>
> 提供されたREADMEを基に、開発参画後に確認・変更した
> 環境構築手順や開発方法を反映しています。
>
> 🟢 追記　新規に追加した項目
>
> 🔵 更新　既存の記載を変更した項目
>
> マークのない項目は、原則として提供時の記載を維持しています。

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

### 🟢 追記｜ローカルでの確認環境

2026年12月25日に Windows の WSL（Ubuntu）から Sail を起動し、以下の構成で3ロールのダッシュボード表示を確認しました。

| 項目 | 確認したバージョン |
|---|---|
| PHP CLI / Laravel | 8.5.13 / 10.50.2 |
| MySQL | 8.4 系 |
| Node.js / npm / Vite | 24.24.0 / 12.2.3 / 5.4.21 |
| PHPUnit | 10.5.63 |

初回テストの結果と未確認事項は[初期調査記録](./docs/initial-assessment.md)にまとめています。

## 🔵 更新｜環境構築手順

以下は新規環境向けの手順です。Windows では Docker Desktop を起動し、WSL の Ubuntu から `docker ps` と `docker compose version` が実行できることを確認してください。既存環境の PHP だけを更新する場合は、手順5の更新手順に進んでください。

### 🔵 更新｜1. リポジトリの clone

GitHub に SSH 鍵を登録済みの場合の例です。以降の手順はリポジトリのルートで実行します。

```bash
mkdir -p ~/coachtech
cd ~/coachtech
git clone git@github.com:Mussy649/certify-lms.git
cd certify-lms
```

### 🔵 更新｜2. 環境変数ファイルの作成

```bash
test -f .env || cp .env.example .env
```

`.env.example` は Sail 向けに設定済みのため、コピーするだけでローカル開発を始められます（外部サービス連携のキーは後述）。

### 🔵 更新｜3. 依存パッケージのインストール（初回のみ）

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

### 🔵 更新｜5. コンテナの起動

```bash
sail up -d
sail ps
sail php -v
sail artisan --version
```

`laravel.test`、`mysql`、`mailpit`、`phpmyadmin` の起動を確認します。MySQL が `healthy` になってから初期化してください。ポートが競合する場合は、他のプロジェクトで使用中のポートと `.env` の設定を照合します。

#### 🟢 追記｜PHP 8.5.12 から 8.5.13 への更新経緯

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

### 🔵 更新｜6. アプリケーションの初期化（新規環境のみ）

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

## 🔵 更新｜テスト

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

## 🟢 追記｜開発フロー

既存の資格学習サービスをチケット単位で開発します。主な対象はバックエンドです。設計方針と実装パターンは [ONBOARDING.md](./ONBOARDING.md) を参照してください。

### 1. 仕様の確認と設計判断

1. 個別チケットの正式要件を確認する。
2. 対象画面を操作し、現在の動作を確認する。
3. 既存のBlade、入力項目、類似機能、関連コードを調査する。
4. 既存テストとデータ構造を確認する。
5. 入力制約、画面遷移、認可、期待動作を整理する。
6. 実装方法と代替案を比較し、採用理由を明確にする。
7. 開発者が仕様と受け入れ条件を確定したうえで、実装・検証を行う。

提供済みのフロントエンドは原則として既存の構成を維持し、個別チケットで必要な範囲に変更を限定します。

### 2. チケット管理

| 種別 | Basic | Advance | 合計 |
|---|---:|---:|---:|
| Story（機能開発） | 9 | 5 | 14 |
| Bug（不具合修正） | 16 | 3 | 19 |
| Task（リファクタリング・パフォーマンス改善） | 2 | 6 | 8 |
| 合計 | 27 | 14 | 41 |

Basicの全件完了後にAdvanceへ進みます。依存関係がある場合は、先行チケットの完了を確認してから着手します。

### 3. ブランチ管理

デフォルトブランチは `main` です。正式な実装チケットでは、最新の `main` から `feature/{チケットID}` を作成します。

B-B-07に着手する場合は、次の手順で `main` を最新化し、作業ブランチに切り替えます。

```bash
git switch main
git pull --ff-only origin main
git switch -c feature/B-B-07
```

- Story、Bug、Taskに共通の命名規則を使用します。
- Basic・Advance別のブランチは作成しません。
- 参画準備や開発環境整備は正式チケットと区別して管理します。

### 4. コミット管理

変更の目的と調査過程を追跡できるように、実装やテストの区切りごとにコミットします。コミットメッセージは英語で記載します。

| 種別 | 内容 |
|---|---|
| `feat` | 機能追加 |
| `fix` | 不具合修正 |
| `test` | テスト追加・修正 |
| `refactor` | リファクタリング |
| `perf` | パフォーマンス改善 |
| `docs` | ドキュメント更新 |
| `chore` | 開発環境・設定変更 |

#### コミットメッセージの例

```text
test: reproduce missing success message after category deletion
fix: display success message after category deletion
test: add regression coverage for category deletion
```

コミット前にステージ済みの差分、機密情報の混入有無、テスト結果、既存機能への影響を確認します。

### 5. Pull Requestの運用

正式チケットごとに、`main` をマージ先とするPull Request（PR）を1件作成します。タイトルにチケットIDを含めます。作業内容に応じて、同じチケットの複数のコミットを1件のPRにまとめることができます。

#### チケット・コミット・Pull Requestの構成例

| 項目 | 内容 |
|---|---|
| チケット | B-B-07 |
| 作業ブランチ | `feature/B-B-07` |
| コミット1 | 不具合の再現テスト作成 |
| コミット2 | 不具合修正 |
| コミット3 | 回帰テスト追加 |
| Pull Request | 上記の変更をまとめた1件 |
| PR本文 | 次の5セクション |
| マージ先 | `main` |

### 6. Pull Request本文の5セクション

[Pull Requestテンプレート](./.github/PULL_REQUEST_TEMPLATE.md) に従い、次の順に記載します。

| セクション | 記載内容 |
|---|---|
| 概要 | チケットIDまたは準備工程IDと変更目的を1〜2行で記載 |
| 調査・設計判断 | 調査した既存実装、不具合の根本原因、設計の採用理由、検討した代替案との比較 |
| 実装内容 | 追加・修正した機能や振る舞い |
| 自動テスト | テスト内容、保証する挙動、`sail artisan test` の結果概要、テストを追加しない場合の理由 |
| 動作確認 | 再現可能な確認手順と証跡 |

### 7. 動作確認と証跡

| 対象 | 確認方法 |
|---|---|
| 一覧・詳細・フォーム等の静的画面 | スクリーンショット |
| 状態遷移・モーダル・非同期更新等 | 画面録画・動画・GIF |
| 不具合修正・改修 | 修正前の状態を記録し、修正後に同じ条件で比較 |
| リファクタリング | 既存動作の維持とテスト結果 |
| パフォーマンス改善 | 改善前後のSQL数や処理結果の比較 |

証跡には認証情報や個人情報を含めません。

### 8. テストと品質管理

[初期調査記録](./docs/initial-assessment.md) には初回のテストで65件の失敗が記録されています。各チケットでは修正前後の結果を比較し、次の点を確認します。

- 修正後に対象テストが成功していること
- 新たなテスト失敗が発生していないこと
- 失敗したテスト名と件数の変化
- 関連機能に意図しない影響がないこと

対象テストから確認し、必要に応じて全体テストを実施します。全チケット完了時に全テストの成功を目指します。

### 9. レビューとマージ

PR作成後、開発者本人が要件と実装の一致、変更差分と影響範囲、テスト結果、動作確認の証跡、機密情報の混入有無を確認します。

セルフレビューは対象コミットIDを明記し、PR本文とは別のコメントに記録します。必要な修正と再確認を終えたら、開発者本人が `main` へマージし、ローカルの `main` を最新化してから次のチケットに進みます。

### 10. 外部サービス連携と機密情報管理

外部サービスとの連携に必要な認証情報は、各開発者が取得し、ローカル環境の `.env` に設定します。

認証情報については、ドキュメントには環境変数名と取得・設定方法のみを記載します。APIキー、秘密鍵、アクセストークン等は、テスト用を含めてREADMEやソースコードに直接記載しません。

環境変数やセットアップ手順を追加する場合は、末尾の[環境変数](#環境変数)に従って `README.md` と `.env.example` を更新します。

`.env.example` には実際の認証情報や秘密値を含めません。

コミット前には `.gitignore`、Gitの追跡状況、ステージ済み差分を確認し、機密情報の混入を防止します。

## 🟢 追記｜AIを活用した開発プロセス

本プロジェクトでは、開発者が要件・仕様・設計方針を判断し、**ChatGPT・Claude Code・Codex CLI・Geminiを役割に応じて使い分ける**開発プロセスを採用しています。

AIの提案や実装結果は、既存コード、正式要件、テスト結果と照合し、開発者が採否を決定します。

### 1. 開発者とAIの役割分担

| 担当 | 主な役割 | 活用内容 |
|---|---|---|
| **開発者** | 意思決定・品質管理 | 要件の解釈、仕様・設計の決定、動作確認、Git管理、最終レビュー |
| **ChatGPT** | 開発計画・設計支援 | 要件整理、設計案の比較、開発計画、AIへの作業指示作成、成果物のレビュー、ドキュメント作成 |
| **Claude Code** | 調査・実装 | 既存コードの調査、原因分析、機能追加、不具合修正、リファクタリング |
| **Codex CLI** | テスト・品質検証 | PHPUnitテストの設計・作成、実装レビュー、セキュリティ確認、Git差分確認、PR作成支援 |
| **Gemini** | セカンドオピニオン | 設計方針や改善案を別の視点から検証し、開発者の判断材料として活用 |

### 2. 開発プロセス

1. **要件・方針の決定**\
   開発者とChatGPTが仕様、変更範囲、受け入れ条件を整理する。

2. **調査・設計**\
   既存実装や類似機能を調査し、開発者が実装方針を決定する。

3. **実装・テスト**\
   Claude Codeが実装を担当し、Codex CLIが再現テストや回帰テストを作成する。

4. **相互レビュー・検証**\
   Claude CodeとCodex CLIが実装とテストを相互にレビューし、必要に応じてChatGPTやGeminiの意見も参考にする。

5. **最終確認・反映**\
   開発者が変更差分、テスト結果、実際の画面動作を確認し、コミット・Pull Request・マージを判断する。

### 3. AIへの作業ルールの共有

Claude CodeとCodex CLIで共通の開発方針と品質基準を共有するため、以下のルールファイルを用意しています。

| ファイル | 役割 |
|---|---|
| [AGENTS.md](./AGENTS.md) | 共通開発規約、役割分担、コーディング規約、DB保護、Git運用 |
| [CLAUDE.md](./CLAUDE.md) | Claude Code固有の実装方針、作業報告、引き継ぎ方法 |
| [pre-commit-review](./.claude/skills/pre-commit-review/SKILL.md) | コミット前の変更差分、機密情報、コード品質の確認 |
| [pr-review](./.claude/skills/pr-review/SKILL.md) | Pull Request作成前・マージ前のレビューと本文作成支援 |

`CLAUDE.md` から `AGENTS.md` を参照し、レビュー用スキルはシンボリックリンクで共有することで、開発規約と確認手順を一元管理しています。

複数のAIが同じファイルを同時に編集することを避け、並行作業が必要な場合はGit worktreeによる作業環境の分離を行う方針です。

AI開発支援ツールの導入は任意であり、アプリケーションの起動・動作には必要ありません。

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
