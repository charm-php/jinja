Chat templates used as compatibility fixtures (each is the template text published with the model, copied from its tokenizer config):

- olmo2.jinja: OLMo 2 (Allen AI), Apache-2.0
- phi3_5.jinja: Phi-3.5 (Microsoft), MIT
- smollm2.jinja: SmolLM2 (Hugging Face), Apache-2.0
- qwen2_5.jinja: Qwen2.5 (Alibaba), Apache-2.0
- qwen3.jinja: Qwen3 (Alibaba), Apache-2.0
- mistral-v0_3.jinja: Mistral 7B Instruct v0.3 (Mistral AI), Apache-2.0

../conversations.json: conversations written for the Skein project (same author as this library).

Added for tests/ChatTemplateTest.php (expected renderings by transformers 5.14, in ../chat-expected.json):

- qwen3_5.jinja: Qwen3.5 (Alibaba), Apache-2.0
- qwen3-coder.jinja: Qwen3-Coder (Alibaba), Apache-2.0
- granite.jinja: Granite (IBM), Apache-2.0
- deepseek-r1.jinja: DeepSeek-R1 (DeepSeek-AI), MIT
- deepseek-v3.jinja: DeepSeek-V3 (DeepSeek-AI), MIT

The other 46 templates of the 57 that were checked against transformers (Llama, Gemma, Phi-4, Mistral Nemo/Small, ... : 627 renderings, all byte-equal) are
under licences that do not allow redistributing them here (or have none), so neither they nor their renderings are shipped; `research/chat-corpus.php` runs
any directory of templates against a recorded `cases.json`.
