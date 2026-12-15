# Optional Lenovo ThinkPad configuration

On a disposable FOG installation, open **Asset Management → Import / Export**, export any current configuration, then select [lenovo-thinkpads.json](lenovo-thinkpads.json). Preview the default merge and confirm only if it matches the intended catalog. Installation never imports the example. `Notebook` is the description of both model records. Check the detected manufacturer alias and inventory source before applying the rules on another system.

| Synthetic asset number | Illustrative `sysproduct` | Other Tag 2 after reconciliation |
| --- | --- | --- |
| ASSET-00001 | 20L9001YSP | T580 |
| ASSET-00002 | 20LAS07R00 | T580 |
| ASSET-00003 | 20N4002VGE | T590 |
| ASSET-00004 | 20N5S4430H | T590 |

The table shows four example hosts. Enter the asset numbers manually in Other Tag 1 if creating these hosts in your lab. Configuration import handles catalog definitions and does not create hosts or assign tags. [model-mappings.json](model-mappings.json) is a synthetic low-level matcher fixture, not the web import format.
