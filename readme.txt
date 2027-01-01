=== AI Puffer – MCP Server for Claude & ChatGPT, with AI Chatbot ===
Contributors: senols
Tags: mcp, chatgpt, claude, chatbot, ai
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.5.54
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manage WordPress from ChatGPT or Claude via MCP. Update posts and WooCommerce products, add an AI chatbot or create AI forms.

== Description ==

**AI Puffer** (formerly AI Power) connects your WordPress site to ChatGPT or Claude. Ask your assistant to draft a post, check a product price or improve a page. You can also build a chatbot for visitors and create AI forms inside WordPress.

### Connect your AI to WordPress (MCP)

Use the chat app you already know. AI Puffer provides the MCP server. You don’t need an API key, SSH or a separate server installation.

* “Read my homepage and suggest three improvements. Don’t change anything.”
* “Find WooCommerce products with missing descriptions and draft a description for the first one.”
* “Which images on my latest post need alt text?”

Work with Gutenberg, Elementor, Yoast SEO, Rank Math, Google Site Kit and more. Available actions depend on your installed plugins, their versions and your WordPress permissions. See [tested integrations](https://aipower.org/plugins/) and [step-by-step examples](https://aipower.org/docs/cookbook/).

**You control access.** Setup defaults to **Trusted**, which allows supported changes, including publishing, deletion and plugin changes, without asking each time. To review sensitive changes first, choose **Standard** in Settings before connecting. For reports and inspections, choose **Read only**. Pause or disconnect an assistant at any time.

### Add an AI chatbot

Let visitors ask about your services, products or opening hours. Setup can use a small sample of published content to prepare a welcome message and suggested questions. Try the chatbot privately before adding it to your site.

Choose its model, instructions and appearance. Add pages, posts, products or FAQs to its knowledge base. Show the chatbot as a floating widget or place it on a page with a block or shortcode.

### Create AI forms

Turn a few answers into a personalized result. For example, ask visitors about their destination, budget and interests to generate a travel itinerary. Start with a template or build your own form, choose a model and test the result before embedding it.

### Start for free

* **2,000 website actions each month** are shared across your account’s sites and assistants. One request can use several actions. Your assistant’s own plan is separate.
* **25 free AI credits each month** are available to eligible accounts after email verification. Use models from OpenAI, Anthropic and Google without an API key. You can also use your own key and pay your provider directly.

### More WordPress tools

The free plugin also includes Content Writer, the editor’s Content Assistant, scheduled automations, image generation, semantic search and usage controls. Developers can use the REST API and signed webhooks. Assistants can run supported WP-CLI commands without shell access.

Optional upgrades add features such as file uploads, multi-step forms, PDF exports, more integrations and higher monthly allowances. [Compare plans](https://aipower.org/pricing/).

== Installation ==

1. In WordPress, open **Plugins → Add New Plugin**, search for **AI Puffer**, then install and activate it.
2. Choose **Connect my AI to WordPress (MCP)**, **Add an AI chatbot**, **Create AI forms** or any combination.
3. To connect an assistant, check your public HTTPS website address and verify your email if asked. Choose **Add to ChatGPT**, **Add to Claude** or **More apps**. More apps includes Antigravity, Cursor, Claude Code and other MCP clients.
4. Follow the prompts in the same browser. Review the site, WordPress user and permissions before selecting **Allow**. Return to WordPress to try your first prompt.
5. For chatbots and forms, choose AI Puffer credits, your own API key or **Set this up later**.

Already installed? Open **AI Puffer → Settings → Connections → Manage my website** for assistants, or **Settings → AI** for models and keys. See the [setup guide](https://aipower.org/docs/start/install/).

== Frequently Asked Questions ==

= Do I need an API key? =

No. Website management uses your assistant account. Chatbots and forms can use AI Puffer credits. Some features, such as web search and live voice, require your own supported provider key.

= What’s the difference between website actions and AI credits? =

Reading a post and updating its title are two website actions. Account and status checks are free.

AI credits pay for model requests from tools like your chatbot. Cost depends on the model, input and output. Monthly credits reset without rolling over. Purchased credits don’t expire. Check both balances in **AI Puffer → Dashboard**. [How AI credits work](https://aipower.org/docs/modules/setup/cloud/).

= Will the chatbot always answer from my website? =

The chatbot can use relevant passages from your knowledge base and the model’s general knowledge. Tell it how to handle missing information and test it with real visitor questions before publishing.

= Is this the same plugin as AI Power? =

Yes. AI Power was renamed AI Puffer. Updating keeps your existing settings, chatbots and content.

= Where does my data go when I use an AI model? =

Your chosen model receives the inputs needed for the feature. These can include prompts, chat history, form responses, excerpts, uploaded files, images, audio and model settings.

* [OpenAI](https://openai.com/) handles text, images, audio, search, moderation and knowledge files. [Privacy](https://openai.com/policies/privacy-policy/)
* [Google Gemini](https://ai.google.dev/gemini-api/docs) handles text, images, audio, video, search and knowledge files. [Privacy](https://policies.google.com/privacy)
* [Anthropic](https://www.anthropic.com/) and [xAI](https://x.ai/) process prompts, images and searches. [Anthropic privacy](https://www.anthropic.com/legal/privacy) · [xAI privacy](https://x.ai/legal/privacy-policy)
* [DeepSeek](https://www.deepseek.com/) processes text. [Privacy](https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html)
* [OpenRouter](https://openrouter.ai/) routes requests to the selected provider. [Privacy](https://openrouter.ai/privacy)
* [Azure OpenAI](https://azure.microsoft.com/en-us/products/ai-foundry/models/openai/) processes text, images, embeddings and audio. [Privacy](https://www.microsoft.com/en-us/privacy/privacystatement)
* [ElevenLabs](https://elevenlabs.io/) receives replies to read aloud. [Replicate](https://replicate.com/) receives image prompts and settings. [ElevenLabs privacy](https://elevenlabs.io/privacy-policy) · [Replicate privacy](https://replicate.com/privacy)

= Which services do optional tools use? =

* Stock image searches send keywords and filters to [Pexels](https://www.pexels.com/), [Pixabay](https://pixabay.com/) or [Openverse](https://openverse.org/). Downloads contact the image host. [Pexels privacy](https://www.pexels.com/privacy-policy/) · [Pixabay privacy](https://pixabay.com/service/privacy/) · [Openverse privacy](https://openverse.org/privacy)
* Knowledge indexing and search send passages or vectors to your chosen embedding provider and store. External stores include [Pinecone](https://www.pinecone.io/), [Qdrant](https://qdrant.tech/) and [Chroma](https://www.trychroma.com/). [Pinecone privacy](https://www.pinecone.io/privacy/) · [Qdrant privacy](https://qdrant.tech/legal/privacy-policy/) · [Chroma privacy](https://www.trychroma.com/privacy)
* Requested browser checks and Lighthouse audits send a public URL and device choice to [Cloudflare](https://www.cloudflare.com/) or [Google PageSpeed Insights](https://pagespeed.web.dev/), respectively. [Cloudflare privacy](https://www.cloudflare.com/privacypolicy/) · [Google privacy](https://policies.google.com/privacy)

Webhooks send signed events to the URLs you enter. Optional paid integrations can read feeds, pages or Google Sheets, send prompts to your Ollama server or deliver mapped fields to Slack, HubSpot, Notion, Pipedrive, Zapier, Make or n8n.

== Screenshots ==

1. Website management: connect assistants such as ChatGPT or Claude, manage their access, and pause or disconnect website management.
2. Dashboard: view AI credits, website-action allowances, usage breakdowns and recent activity separately.
3. Chatbots: choose the AI model, instructions and knowledge sources, with a live chatbot preview.
4. Content Writer: draft a post from a topic and keywords, and choose the model, length and post status.
5. AI Forms: build forms from fields and write prompts using visitor input.
6. Images: generate images with your connected provider and browse your image history.
7. Automations: schedule content creation from topics, feeds, URLs or spreadsheets.
8. Knowledge Base: add questions and answers, text, websites or files, and choose where they are indexed.
9. Guided setup: connect an assistant to WordPress, add a chatbot or create AI forms.

== External services ==

[AI Puffer](https://aipower.org/) operates the account and AI service shown as **AI Puffer Cloud** in Settings and the [MCP service](https://aipower.org/manage-your-website/). Our [terms](https://aipower.org/terms-and-conditions/) and [privacy policy](https://aipower.org/privacy-policy/) apply to both.

* **Account.** After you accept the terms and start connecting, we receive site and installation details and diagnostics such as versions, timing and errors, even if setup fails. We process your IP address to limit abuse. Connected sites send setup progress and account requests.
* **Assistants.** Starting in an assistant directory sends the site address you enter. When you enable website management, our relay registers the site, user and permissions. Requests and results, including requested private content, pass between WordPress and your chosen assistant. We record activity and usage. Your assistant’s terms also apply.
* **AI tools.** With AI credits, we forward requests to your model provider, sometimes through OpenRouter, and record credit usage. With your own key, your site sends requests directly to the provider or custom endpoint you configure.
* **Chatbot setup.** To personalize a new chatbot, setup may send the site title, tagline and published excerpts to your chosen model. This can use credits or incur provider charges.

= Registration and purchases =

[Freemius](https://freemius.com/) registers your site when you connect a new account, activate a license or sign up for product emails. It receives your name, email, site URL and installation details. It handles verification, pricing and checkout as Merchant of Record. If you submit deactivation feedback, the plugin sends it to Freemius on deletion. Choose **Anonymous feedback** to avoid registering the site through feedback. [Freemius privacy](https://freemius.com/privacy/)

Product emails are optional. Freemius may sync your email, preferences and installation or purchase status with [Mailchimp](https://mailchimp.com/) to manage subscriptions and exclusions. You can unsubscribe in any marketing email. [Mailchimp privacy](https://www.intuit.com/privacy/statement/)

= Optional services =

WordPress stores chat logs, usage records and local knowledge on your site. Your selected providers can receive prompts, form responses, media and relevant passages. Image searches, external storage, page checks and connected apps share data with the services you use.

See the FAQ for individual services and their policies, or read [what each service receives and how long records are kept](https://aipower.org/docs/reference/privacy-and-data/).

== Source code ==

The free edition's original JavaScript and CSS, build tools and instructions are available in the [public source repository](https://github.com/aipuffer/gpt3-ai-content-generator). Version tags identify source snapshots matching the corresponding free release.

== Upgrade Notice ==

= 2.5.54 =
Connect Antigravity directly and edit more Elementor pages without saving them manually first.

== Changelog ==

= 2.5.54 =
* Added a direct Antigravity setup option and clarified when assistants may ask for approval.
* Fixed an issue that prevented assistants from editing some Elementor pages.
* Edit text around existing shortcodes and ads, add or rearrange supported Elementor widgets, and move a standalone AdSense unit into an HTML widget.

= 2.5.53 =
* Improved reporting for unconfirmed website changes and unsupported post types.

= 2.5.52 =
* Connected assistants can manage WooCommerce products, stock, categories, coupons and private order notes with more WordPress commands.
* Improved guidance for term names, permalink refreshes and protected database tables.
* Reduced database checks and routine cleanup during assistant requests. Added timing details to help diagnose slow connections.

= 2.5.51 =
* Connected assistants can copy posts to drafts, filter by public custom fields and preview text replacements by table.
* Assistants can set a title when publishing a draft, import dated comments and use more WordPress management options.
