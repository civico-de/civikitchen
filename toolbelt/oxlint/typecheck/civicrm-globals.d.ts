// Extensions can augment these settings with declarations from a test page.
interface CiviKitchenCRMSettings {}
interface CiviKitchenCRMVars {}
declare var CRM: keyof (CiviKitchenCRMSettings & CiviKitchenCRMVars) extends never
  ? any
  : CiviKitchenCRMSettings & {
      vars: CiviKitchenCRMVars & { [name: string]: any };
      [name: string]: any;
    };
declare var cj: any;
declare var jQuery: any;
declare var $: any;
declare var _: any;
declare var angular: any;
declare function ts(text: string, params?: object): string;
declare var Backdrop: any;
declare var CKEDITOR: any;
declare var ToolbarConfigurator: any;
declare var monaco: any;
declare var require: any;
declare var marked: any;
declare var jsyaml: any;
declare function prettyPrintOne(source: string, language?: string, lineNumbers?: number | boolean): string;
