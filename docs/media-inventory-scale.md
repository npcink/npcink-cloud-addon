# 媒体清单总量改造前归档（d7430ee）

原宿主调用 `Npcink_Cloud_Media_Inventory::snapshot`，先读 `npcink_cloud_native_media_scope`，旧清单优先，再扫最新及历史页。100 条时停止添加，`Npcink_Cloud_Native_Media_Transport::pins` 又拒绝超出 100 的清单，导致第 101 张无法正常进入或被检索。Cloud 计划见 `docs/engineering/free-index-evidence.md`：500 篇普通文章与 2000 图估计 ¥1.559，不代表实测覆盖率。Addon 不作套餐或成本判断。

计划：只对新增发现分批，复核全部旧授权与恢复 ID，保留 CLI、角色、同意、文件与 SQL 复查、CAS、单次撤回和交付保护。不得把部分页面当作全量替换；需与 Cloud 和开发宿主配对验证 101、跨页、旧图撤回和恢复。停用先暂停宿主，不截断旧记录，超过旧边界时不可单独回退旧版。仅有实测资源压力再调整技术批量。尚未部署。
