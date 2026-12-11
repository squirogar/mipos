<?php
/**
 * Mi_POS_XLSX_Writer
 *
 * Generador mínimo de archivos .xlsx (Excel), sin dependencias externas
 * como PhpSpreadsheet. Un archivo .xlsx es, en el fondo, un .zip con
 * varios XML adentro (formato "Office Open XML") — esta clase arma esos
 * XML a mano y los comprime con ZipArchive, que ya viene incluido en PHP.
 *
 * Soporta lo suficiente para un reporte tabular: una sola hoja, celdas de
 * texto y numéricas, y la primera fila en negrita (para el título). No
 * soporta fórmulas, múltiples hojas ni estilos avanzados — no hace falta
 * para este caso de uso.
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_XLSX_Writer {

	/** @var array<array<int|float|string>> */
	private $rows = array();

	/**
	 * Agrega una fila. Cada elemento puede ser texto o número; el tipo de
	 * celda se detecta automáticamente.
	 *
	 * @param array $row
	 */
	public function add_row( array $row ) {
		$this->rows[] = $row;
	}

	/**
	 * Genera el archivo .xlsx y lo envía al navegador como descarga,
	 * terminando la ejecución (como cualquier descarga de archivo).
	 *
	 * @param string $filename
	 */
	public function output( $filename ) {
		$tmp_file = wp_tempnam( 'mi-pos-export' );

		$zip = new ZipArchive();
		$zip->open( $tmp_file, ZipArchive::OVERWRITE );

		$zip->addFromString( '_rels/.rels', $this->rels_xml() );
		$zip->addFromString( '[Content_Types].xml', $this->content_types_xml() );
		$zip->addFromString( 'docProps/core.xml', $this->core_xml() );
		$zip->addFromString( 'docProps/app.xml', $this->app_xml() );
		$zip->addFromString( 'xl/workbook.xml', $this->workbook_xml() );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', $this->workbook_rels_xml() );
		$zip->addFromString( 'xl/styles.xml', $this->styles_xml() );
		$zip->addFromString( 'xl/worksheets/sheet1.xml', $this->sheet_xml() );

		$zip->close();

		nocache_headers();
		header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Content-Length: ' . filesize( $tmp_file ) );

		readfile( $tmp_file );
		unlink( $tmp_file );
		exit;
	}

	private function rels_xml() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
			'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>' .
			'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>' .
			'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>' .
			'</Relationships>';
	}

	private function content_types_xml() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' .
			'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' .
			'<Default Extension="xml" ContentType="application/xml"/>' .
			'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' .
			'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' .
			'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' .
			'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>' .
			'<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>' .
			'</Types>';
	}

	private function core_xml() {
		$date = gmdate( 'Y-m-d\TH:i:s\Z' );

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">' .
			'<dc:creator>Mi POS</dc:creator>' .
			'<dcterms:created xsi:type="dcterms:W3CDTF">' . $date . '</dcterms:created>' .
			'<dcterms:modified xsi:type="dcterms:W3CDTF">' . $date . '</dcterms:modified>' .
			'</cp:coreProperties>';
	}

	private function app_xml() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">' .
			'<Application>Mi POS</Application>' .
			'</Properties>';
	}

	private function workbook_xml() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' .
			'<sheets><sheet name="Reporte" sheetId="1" r:id="rId1"/></sheets>' .
			'</workbook>';
	}

	private function workbook_rels_xml() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
			'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>' .
			'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>' .
			'</Relationships>';
	}

	/**
	 * Estilos mínimos: fuente normal (índice 0) y fuente en negrita
	 * (índice 1, usada en la primera fila). Lo justo para que Excel abra
	 * el archivo sin errores y el título se vea destacado.
	 */
	private function styles_xml() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' .
			'<fonts count="2">' .
			'<font><sz val="11"/><name val="Calibri"/></font>' .
			'<font><b/><sz val="12"/><name val="Calibri"/></font>' .
			'</fonts>' .
			'<fills count="1"><fill><patternFill patternType="none"/></fill></fills>' .
			'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>' .
			'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0"/></cellStyleXfs>' .
			'<cellXfs count="2">' .
			'<xf numFmtId="0" fontId="0" xfId="0"/>' .
			'<xf numFmtId="0" fontId="1" xfId="0"/>' .
			'</cellXfs>' .
			'</styleSheet>';
	}

	private function sheet_xml() {
		$xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' .
			'<sheetData>';

		foreach ( $this->rows as $row_index => $row ) {
			$xml .= '<row r="' . ( $row_index + 1 ) . '">';

			foreach ( $row as $col_index => $value ) {
				$cell_ref = $this->column_letter( $col_index ) . ( $row_index + 1 );
				$style_id = ( 0 === $row_index ) ? '1' : '0'; // primera fila (título) en negrita

				if ( is_numeric( $value ) && '' !== $value ) {
					$xml .= '<c r="' . $cell_ref . '" s="' . $style_id . '"><v>' . (string) $value . '</v></c>';
				} else {
					$xml .= '<c r="' . $cell_ref . '" t="inlineStr" s="' . $style_id . '"><is><t xml:space="preserve">' . $this->escape_xml( (string) $value ) . '</t></is></c>';
				}
			}

			$xml .= '</row>';
		}

		$xml .= '</sheetData></worksheet>';

		return $xml;
	}

	/**
	 * Convierte un índice de columna (0, 1, 2...) a su letra de Excel
	 * (A, B, ... Z, AA, AB...).
	 *
	 * @param int $index
	 * @return string
	 */
	private function column_letter( $index ) {
		$letters = '';

		while ( $index >= 0 ) {
			$letters = chr( ( $index % 26 ) + 65 ) . $letters;
			$index   = intdiv( $index, 26 ) - 1;
		}

		return $letters;
	}

	private function escape_xml( $text ) {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}
}